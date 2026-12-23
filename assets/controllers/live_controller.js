import { Controller } from '@hotwired/stimulus';
import { renderFragments, skipIfStale } from '../live/fragments.js';
import { Renewal } from '../live/renewal.js';
import { requestState } from '../live/state_request.js';

/*
 * Surveille le direct d'une page. Trois champs, qui ne changent que dans ce fichier :
 *   state     la connexion (attribut data-live-state) ;
 *   access    ce que le serveur accorde : granted, expired (session expirée), forbidden (403) ou missing (404) ;
 *   attempt   le rattrapage en cours, ou null. Il ne sert qu'à écarter un rattrapage dépassé : celui qui n'est plus « attempt » ne change rien.
 * paint() n'écrit dans la page que ce qu'il déduit de state et d'access.
 *
 * Un rattrapage redemande l'état au serveur. Il « réussit » quand le score reçu est affiché. Les passages de state, par destination :
 *   -> connecting   au chargement, si la page a une source.
 *   -> unavailable  au chargement d'une page sans source (ouverte sur un autre hôte que le hub) ; ou rattrapage réussi, sans source.
 *   -> live         rattrapage réussi, flux ouvert (depuis connecting, lost ou stopped).
 *   -> lost         lostAfter ms après le chargement, une coupure ou un rattrapage raté, si rien n'a réussi depuis (depuis connecting, live
 *                   ou unavailable).
 *   -> stopped      giveUpAfter ms après le même moment (jamais sans source), depuis connecting, live ou lost ; ou tout de suite, depuis
 *                   n'importe quel état, sur un 403 ou un 404 : sans retour, plus rien ne part.
 *
 * Quand un rattrapage part : à l'ouverture du flux (tout de suite la première fois, après environ 1 s ensuite), après un échec si le
 * flux est ouvert (RETRY_DELAYS), toutes les resyncEvery ms si la page est visible, quand elle le redevient, et à l'échéance du
 * renouvellement (Renewal).
 */
const STATUS = {
    connecting: 'Connexion en cours…',
    live: 'En direct',
    lost: 'Connexion perdue, reprise en cours…',
    stopped: 'Direct interrompu. ',
    unavailable: 'Direct indisponible à cette adresse : les scores se mettent à jour toutes les minutes.',
};
const LIVE_WITHOUT_SESSION = 'Score en direct, saisie interrompue.';
const NOTICES = {
    expired: 'Votre session a expiré : le panneau de saisie n\'est plus à jour. ',
    forbidden: 'Vous n\'avez plus accès à ce panneau.',
    missing: 'Ce match n\'existe plus.',
};
// Le premier délai, nul, ne sert qu'à la première connexion de la page : rien n'a été coupé, aucune raison d'attendre.
const RETRY_DELAYS = [0, 1000, 2000, 4000, 8000, 15000];
// Un clic de saisie à moins de SAME_GESTURE ms du précédent, ou de la fin du dernier envoi, est le même geste. Ces deux valeurs sont
// gardées ici, et non dans le contrôleur : après une saisie, Turbo remplace la page, donc le contrôleur, parfois entre les deux clics
// d'un double clic.
const SAME_GESTURE = 700;
let lastSendAt = -Infinity;
let sending = null; // L'envoi de saisie en cours (FormSubmission de Turbo), ou null.

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['status', 'session'];
    static values = {
        // L'adresse qui rend l'état actuel, en fragments Turbo Stream.
        stateUrl: String,
        // Page de l'arbitre : l'état PUBLIC du même match, demandé quand la session a expiré, et l'adresse où se reconnecter.
        publicStateUrl: String,
        loginUrl: String,
        // Le hub ferme chaque flux au bout de neuf minutes environ et le navigateur revient en quelques secondes : personne n'a besoin
        // de le lire, d'où l'attente avant « Connexion perdue ».
        lostAfter: { type: Number, default: 5000 },
        giveUpAfter: { type: Number, default: 30000 },
        // Un rattrapage périodique, en ms ; 0 : jamais.
        resyncEvery: { type: Number, default: 60000 },
        // Page de l'arbitre : recharger après renewAfter ms (0 : jamais), en attendant au plus renewLimit ms la fin d'une saisie.
        renewAfter: { type: Number, default: 0 },
        renewLimit: { type: Number, default: 0 },
    };

    connect() {
        this.access = 'granted';
        this.attempt = null;
        this.retries = 0;
        this.source = this.element.querySelector('turbo-mercure-stream-source');
        if (this.resyncEveryValue > 0) {
            this.resyncTimer = setInterval(() => this.resync(), this.resyncEveryValue);
        }
        if (!this.source) {
            this.show('unavailable');

            return;
        }

        this.show('connecting');
        this.startCountdown();
        if (this.renewAfterValue > 0) {
            this.renewal = new Renewal({ after: this.renewAfterValue, limit: this.renewLimitValue, askServer: () => this.catchUp() });
        }
        // Dans une copie gardée par Turbo, « connected » date de la page quittée. On le retire : si le flux est vraiment ouvert, la source
        // le remet aussitôt ; sinon, elle le posera à l'ouverture.
        this.source.removeAttribute('connected');
        this.observer = new MutationObserver((records) => this.streamChanged(records));
        this.observer.observe(this.source, { attributes: true, attributeFilter: ['connected'], attributeOldValue: true });
        if (this.isStreamOpen()) {
            this.scheduleCatchUp();
        }
    }

    disconnect() {
        this.stopWatching();
        this.access = 'granted';
        this.show(null);
    }

    // Plus rien ne partira tout seul, et le rattrapage en cours ne compte plus.
    stopWatching() {
        this.observer?.disconnect();
        this.renewal?.stop();
        this.renewal = null;
        clearInterval(this.resyncTimer);
        this.stopCountdown();
        this.cancelCatchUp();
    }

    // --- Les événements du document, branchés par data-action (templates/live/_source.html.twig).

    guardVersion(event) {
        skipIfStale(event);
    }

    // Un double clic compterait deux buts : le panneau a déjà la nouvelle version au second clic, et le serveur l'accepterait. Un envoi
    // ignoré relance le délai, sinon une rafale finirait par en laisser passer un autre. On écoute « click » (Entrée et Espace en font
    // un aussi) et non « submit » : son timeStamp est l'instant du geste, même si la page, occupée, le traite plus tard.
    ignoreRepeatedSend(event) {
        if (!event.target.closest('.panel button')) {
            return;
        }
        if (sending || event.timeStamp - lastSendAt < SAME_GESTURE) {
            event.preventDefault();
        }
        lastSendAt = event.timeStamp;
    }

    // Pendant l'envoi, Turbo désactive le bouton, qui n'émet alors plus aucun « click » : une rafale continuerait sans que la garde la
    // voie. Le délai repart donc de la fin de l'envoi.
    sendStarted({ detail: { formSubmission } }) {
        if (formSubmission.formElement.closest('.panel')) {
            sending = formSubmission;
        }
    }

    sendEnded({ detail: { formSubmission } }) {
        if (formSubmission === sending) {
            sending = null;
            lastSendAt = performance.now();
        }
    }

    visibilityChanged() {
        if (!document.hidden) {
            this.catchUp();
        }
    }

    // Turbo va copier la page, pour la montrer au retour arrière : la copie ne doit rien dire d'une connexion qui sera périmée. La page,
    // elle, peut rester affichée (changement d'ancre) : on la rétablit après la copie, que Turbo prend au tour de boucle suivant.
    hideFromCache() {
        this.paint(null, 'granted');
        setTimeout(() => setTimeout(() => this.paint()));
    }

    // --- La connexion au hub. La source porte l'attribut « connected » tant que son flux est ouvert.

    isStreamOpen() {
        return this.source?.hasAttribute('connected') ?? false;
    }

    // Une coupure et un retour peuvent arriver ensemble : des messages ont pu être manqués, c'est une nouvelle ouverture.
    streamChanged(records) {
        if (!this.isStreamOpen()) {
            this.cancelCatchUp();
            this.startCountdown();
        } else if (records.some((record) => null === record.oldValue)) {
            this.resetRetries();
            this.scheduleCatchUp();
        }
    }

    // Quelque chose ne va pas : le dire si rien n'est revenu à la normale à temps. Sans effet si le compte à rebours a déjà commencé.
    startCountdown() {
        this.countdown ??= [
            setTimeout(() => this.show('lost'), this.lostAfterValue),
            this.source && setTimeout(() => this.show('stopped'), this.giveUpAfterValue),
        ];
    }

    stopCountdown() {
        this.countdown?.forEach((timer) => clearTimeout(timer));
        this.countdown = null;
    }

    // --- Le rattrapage. Un nouveau remplace l'ancien.

    async catchUp() {
        if (!this.hasStateUrlValue || this.isRefused()) {
            return;
        }
        this.cancelCatchUp();
        const attempt = new AbortController();
        this.attempt = attempt;
        const answer = await requestState({ url: this.stateUrlValue, publicUrl: this.publicStateUrlValue, signal: attempt.signal });
        if (answer?.fragments && attempt === this.attempt) {
            await renderFragments(answer.fragments);
        }
        // Rien n'est retenu avant ce point : ni « En direct » avant que le score soit affiché, ni le retour de la session par un
        // rattrapage qui a été remplacé entre-temps (le suivant le constatera à son tour).
        if (attempt !== this.attempt) {
            return;
        }
        this.attempt = null;
        if (answer) {
            this.accept(answer.access);
        } else {
            this.startCountdown();
            if (this.isStreamOpen()) {
                this.scheduleCatchUp();
            }
        }
    }

    accept(access) {
        const sessionIsBack = 'expired' === this.access && 'granted' === access;
        this.access = access;
        if (this.isRefused()) {
            this.stopWatching();
            this.show('stopped');

            return;
        }
        this.resetRetries();
        if (!this.source || this.isStreamOpen()) {
            this.stopCountdown();
            this.state = this.source ? 'live' : 'unavailable';
        }
        this.paint();
        if ('expired' === access) {
            // Recharger montrerait la page de connexion à la place du panneau.
            this.renewal?.stop();
        } else {
            if (sessionIsBack) {
                this.renewal?.makeDue();
            }
            this.renewal?.renewIfDue();
        }
    }

    isRefused() {
        return 'forbidden' === this.access || 'missing' === this.access;
    }

    // Chaque essai attend plus longtemps que le précédent. La part de hasard (50 à 100 % du délai) évite que toutes les pages reviennent
    // ensemble après une panne du serveur.
    scheduleCatchUp() {
        clearTimeout(this.retryTimer);
        const delay = RETRY_DELAYS[Math.min(this.retries, RETRY_DELAYS.length - 1)];
        ++this.retries;
        this.retryTimer = setTimeout(() => this.catchUp(), delay * (0.5 + Math.random() / 2));
    }

    // Tout va bien : le prochain essai attendra le plus petit délai (nul si la page ne s'est encore jamais connectée).
    resetRetries() {
        this.retries = Math.min(this.retries, 1);
    }

    cancelCatchUp() {
        clearTimeout(this.retryTimer);
        this.retryTimer = null;
        this.attempt?.abort();
        this.attempt = null;
    }

    // Le filet : il corrige un score dont le message n'est jamais arrivé.
    resync() {
        if (!document.hidden && !this.attempt && !this.retryTimer) {
            this.catchUp();
        }
    }

    // --- Ce que la page affiche.

    show(state) {
        this.state = state;
        this.paint();
    }

    // Le seul endroit qui écrit dans la page. Peut être rappelé à tout moment : ce qui est déjà affiché n'est pas réécrit.
    paint(state = this.state, access = this.access) {
        const notice = NOTICES[access];
        setData(this.element, 'liveState', state);
        setData(this.element, 'liveSession', notice && access);
        if (!this.hasStatusTarget || !this.hasSessionTarget) {
            return;
        }

        const status = 'live' === state && 'expired' === access ? LIVE_WITHOUT_SESSION : STATUS[state];
        setContent(this.statusTarget, status, 'stopped' === state && reloadLink());
        setContent(this.sessionTarget, notice, 'expired' === access && this.hasLoginUrlValue && link('Se reconnecter', this.loginUrlValue));
        this.sessionTarget.hidden = !notice;
    }
}

function setData(element, name, value) {
    if (!value) {
        delete element.dataset[name];
    } else if (value !== element.dataset[name]) {
        element.dataset[name] = value;
    }
}

// Réécrire le même texte le ferait relire par un lecteur d'écran, et ferait perdre le focus au lien.
function setContent(target, ...parts) {
    const content = document.createDocumentFragment();
    content.append(...parts.filter(Boolean));
    if (content.textContent !== target.textContent) {
        target.replaceChildren(content);
    }
}

function link(text, href) {
    return Object.assign(document.createElement('a'), { textContent: text, href });
}

function reloadLink() {
    const reload = link('Recharger la page', window.location.href);
    // Un vrai rechargement : une visite Turbo vers la même adresse ne referait pas la connexion.
    reload.dataset.turbo = 'false';

    return reload;
}
