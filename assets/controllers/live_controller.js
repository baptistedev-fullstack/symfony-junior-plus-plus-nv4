import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { Renewal } from '../live/renewal.js';

/*
 * États (data-live-state = le texte affiché), et ce qui fait passer de l'un à l'autre :
 *   connecting   au chargement. -> live au premier rattrapage réussi, flux ouvert. -> lost si lostAfter passe sans cela.
 *   live         flux ouvert ET dernier rattrapage réussi. -> lost lostAfter ms après une coupure ou un rattrapage raté.
 *   lost         -> live au premier rattrapage réussi, flux ouvert. -> stopped si giveUpAfter passe sans retour à « live ».
 *   stopped      « Direct interrompu » avec un lien. -> live au premier rattrapage réussi, flux ouvert (les essais continuent).
 *   unavailable  page sans source (hôte autre que le hub). -> lost lostAfter ms après l'échec d'un rattrapage du filet périodique,
 *                et retour ici au premier succès.
 * Un 403 ou un 404 au rattrapage mène à stopped et arrête tout essai. « Session expirée » n'est pas un état : c'est un message
 * (data-live-session). Une fois l'état public appliqué, le texte du statut devient « Score en direct, saisie interrompue. » si l'état
 * est live ; dans un autre état (sans source : « Direct indisponible… »), le texte de cet état reste affiché.
 * Les rattrapages réussis se font toujours avec la garde de version. Le premier rattrapage d'une première connexion part tout de suite ;
 * après une reconnexion il attend 1 s. Un échec se rejoue seulement si le flux est ouvert : après 1 s si c'est le premier échec
 * d'une première connexion, sinon après 2 s, puis 4, 8 et 15 s (50 à 100 % de chaque délai : les pages ne repartent pas ensemble).
 * Le filet lance un rattrapage toutes les resyncEvery ms si la page est visible.
 * La copie que Turbo garde de la page (turbo:before-cache) n'a ni état, ni texte d'état, ni message de session : montrée au retour
 * arrière, elle ne dit jamais « En direct ». Elle garde pourtant « connected » (la source le remet aussitôt qu'on le retire, si son flux
 * est ouvert) : connect() le retire donc toujours avant de le lire, et ne croit le flux ouvert que si la source le remet. Une page qui reste
 * affichée (changement d'ancre) retrouve son état et son texte juste après la copie.
 */
const TEXTS = {
    connecting: 'Connexion en cours…',
    live: 'En direct',
    lost: 'Connexion perdue, reprise en cours…',
    stopped: 'Direct interrompu.',
    unavailable: 'Direct indisponible à cette adresse : les scores se mettent à jour toutes les minutes.',
};
const SESSION_EXPIRED_STATUS = 'Score en direct, saisie interrompue.';
const RETRY_DELAYS = [1000, 2000, 4000, 8000, 15000];
const ATTEMPT_TIMEOUT = 5000;

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['status', 'session'];
    static values = {
        // L'adresse qui rend l'état actuel, en fragments Turbo Stream.
        stateUrl: String,
        // Page de l'arbitre : l'état PUBLIC du même match, demandé quand stateUrl redirige vers la connexion.
        publicStateUrl: String,
        giveUpAfter: { type: Number, default: 30000 },
        // Temps sans retour à la normale avant d'écrire « Connexion perdue » : le hub ferme chaque flux au bout de neuf minutes environ
        // et le navigateur revient en quelques secondes, ce que personne n'a besoin de lire.
        lostAfter: { type: Number, default: 5000 },
        // Un rattrapage périodique, en ms ; 0 : jamais.
        resyncEvery: { type: Number, default: 60000 },
        // Page de l'arbitre : recharger après renewAfter ms (0 : jamais), en attendant au plus renewLimit ms une saisie en cours.
        renewAfter: { type: Number, default: 0 },
        renewLimit: { type: Number, default: 0 },
        // Où reconnecter l'arbitre quand sa session a expiré.
        loginUrl: String,
    };

    connect() {
        this.gone = false;
        this.halted = false;
        this.sessionExpired = false;
        this.renewalDue = false;
        this.state = null;
        this.pending = null;
        this.attempt = 0;
        this.giveUpTimer = null;
        this.lostTimer = null;
        this.retryTimer = null;
        this.resyncTimer = null;
        this.renewal = null;
        this.everConnected = false;
        this.catchUps = 0;
        this.noticeKind = null;
        this.source = this.element.querySelector('turbo-mercure-stream-source');

        this.guard = (event) => this.guardVersion(event);
        document.addEventListener('turbo:before-stream-render', this.guard);
        this.onVisibility = () => this.visibilityChanged();
        document.addEventListener('visibilitychange', this.onVisibility);
        this.beforeCache = () => this.cleanForCache();
        document.addEventListener('turbo:before-cache', this.beforeCache);

        this.scheduleResync();

        // Sans source (la page de l'arbitre sur un autre hôte que le hub : pas de cookie possible), il n'y a ni flux à surveiller
        // ni cookie à renouveler. Seul le filet périodique met la page à jour.
        if (!this.source) {
            this.setState('unavailable');

            return;
        }

        // Un attribut « connected » venu d'une copie gardée par Turbo ne dit rien du flux de cette page. Un flux vraiment ouvert le
        // remet aussitôt, une source qui s'ouvre plus tard le posera à l'ouverture : seul ce que la source dit maintenant compte.
        this.source.removeAttribute('connected');
        this.setState('connecting');
        this.observer = new MutationObserver((records) => this.connectionChanged(records));
        this.observer.observe(this.source, { attributes: true, attributeFilter: ['connected'], attributeOldValue: true });
        this.startGivingUp();
        this.startLosing();
        if (this.renewAfterValue > 0) {
            this.renewal = new Renewal({
                after: this.renewAfterValue,
                limit: this.renewLimitValue,
                // À l'échéance : rattraper d'abord, visiter seulement si le serveur répond (voir settle()).
                due: () => {
                    this.renewalDue = true;
                    this.catchUp();
                },
            });
            this.renewal.start();
        }
        if (this.source.hasAttribute('connected')) {
            this.attempt = 0;
            this.everConnected = true;
            this.catchUp();
        }
    }

    disconnect() {
        this.gone = true;
        document.removeEventListener('turbo:before-stream-render', this.guard);
        document.removeEventListener('visibilitychange', this.onVisibility);
        document.removeEventListener('turbo:before-cache', this.beforeCache);
        this.observer?.disconnect();
        this.observer = null;
        clearTimeout(this.giveUpTimer);
        clearTimeout(this.lostTimer);
        clearTimeout(this.resyncTimer);
        this.cancelAttempts();
        this.renewal?.stop();
        this.renewal = null;
        // Un élément reconnecté (la page garde le même élément) doit repartir à neuf, sans l'état de sa connexion précédente.
        this.element.removeAttribute('data-live-state');
    }

    // --- La garde de version, contrôlée à l'arrivée puis juste avant le rendu (Turbo attend un affichage entre les deux,
    // pendant lequel un fragment plus récent peut passer devant).
    guardVersion(event) {
        if (this.isStale(event.target)) {
            event.preventDefault();

            return;
        }
        const render = event.detail.render;
        event.detail.render = (element) => (this.isStale(element) ? undefined : render(element));
    }

    // Ignoré si l'écran a une version et que le fragment n'en a pas une plus grande. Sans version à l'écran, rien à comparer.
    isStale(stream) {
        const current = versionOf(document.getElementById(stream.getAttribute('target') ?? ''));
        if (null === current) {
            return false;
        }
        const incoming = versionOf(stream);

        return null === incoming || incoming <= current;
    }

    // --- La connexion. Plusieurs changements peuvent arriver ensemble : une disparition suivie d'une apparition vaut « connecté »
    // (des messages ont pu être manqués : rattrapage), une apparition suivie d'une disparition vaut « perdu ».
    connectionChanged(records) {
        if (!this.source.hasAttribute('connected')) {
            this.cancelAttempts();
            this.startLosing();
            this.startGivingUp();
        } else if (records.some((record) => record.oldValue === null)) {
            this.attempt = 0;
            if (this.everConnected) {
                // Une reconnexion : le premier rattrapage attend 50 à 100 % d'une seconde, car après une coupure du serveur toutes les
                // pages se reconnectent ensemble.
                this.scheduleRetry();
            } else {
                // La première connexion de la page : rien n'a été coupé, aucune raison d'attendre.
                this.catchUp();
            }
            this.everConnected = true;
        }
    }

    // Écrit « Connexion perdue » si rien n'est revenu à la normale dans lostAfter ms.
    startLosing() {
        if (this.lostTimer || 'lost' === this.state || 'stopped' === this.state || this.halted) {
            return;
        }
        this.lostTimer = setTimeout(() => {
            this.lostTimer = null;
            this.setState('lost');
        }, this.lostAfterValue);
    }

    // Écrit « Direct interrompu » si le flux n'est pas revenu à « live » dans giveUpAfter ms.
    startGivingUp() {
        if (this.giveUpTimer || this.halted) {
            return;
        }
        this.giveUpTimer = setTimeout(() => {
            this.giveUpTimer = null;
            this.setState('stopped');
        }, this.giveUpAfterValue);
    }

    // --- Le rattrapage. Un seul à la fois : un nouveau abandonne l'ancien. Ce qui arrive après la déconnexion du contrôleur ou
    // après l'abandon est ignoré.
    async catchUp() {
        if (!this.hasStateUrlValue || this.halted) {
            return;
        }
        this.cancelAttempts();
        const pending = new AbortController();
        this.pending = pending;
        const run = ++this.catchUps;

        let outcome = await this.request(this.stateUrlValue, pending);
        if ('redirect' === outcome.kind && this.hasPublicStateUrlValue) {
            // Session expirée : le panneau privé est perdu, mais le score public peut encore être rattrapé.
            const publicOutcome = await this.request(this.publicStateUrlValue, pending);
            outcome = 'ok' === publicOutcome.kind ? { kind: 'public', fragments: publicOutcome.fragments } : publicOutcome;
        }
        if (this.gone || this.pending !== pending) {
            return;
        }
        this.pending = null;
        await this.settle(outcome, run);
    }

    // Une demande d'état, abandonnée au bout de 5 s. Rend toujours un résultat : ok, redirect, gone ou failed.
    async request(url, pending) {
        const timeout = setTimeout(() => pending.abort(), ATTEMPT_TIMEOUT);
        try {
            const response = await fetch(url, {
                signal: pending.signal,
                // Une redirection (session expirée) n'est pas suivie : sa page de connexion ne s'afficherait pas comme un fragment.
                redirect: 'manual',
                credentials: 'same-origin',
                // Un appel de script : Symfony ne retient pas cette adresse comme page d'arrivée après la reconnexion.
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if ('opaqueredirect' === response.type || (response.status >= 300 && response.status < 400)) {
                return { kind: 'redirect' };
            }
            if (403 === response.status || 404 === response.status) {
                return { kind: 'gone', status: response.status };
            }
            if (200 === response.status && response.headers.get('Content-Type')?.includes('turbo-stream')) {
                return { kind: 'ok', fragments: await response.text() };
            }
        } catch {
            // Coupure, délai dépassé ou demande abandonnée : un échec.
        } finally {
            clearTimeout(timeout);
        }

        return { kind: 'failed' };
    }

    async settle(outcome, run) {
        if ('ok' === outcome.kind || 'public' === outcome.kind) {
            const expired = 'public' === outcome.kind;
            const sessionBack = this.sessionExpired && !expired;
            this.sessionExpired = expired;
            if (expired) {
                this.renewalDue = false;
                this.renewal?.suspend();
                this.showNotice('expired');
            } else {
                this.hideNotice();
            }
            // Turbo rend les fragments un peu plus tard : « En direct » ne s'écrit qu'après, sinon l'ancien score resterait un instant
            // sous ce texte. renderPromise est un champ interne de <turbo-stream> (Turbo 8.0.23) : s'il disparaît dans une version
            // suivante, l'attente est vide et le défaut revient, sans erreur (testACatchUpAnswering500… le voit) ; à revérifier à
            // chaque mise à jour de Turbo.
            Turbo.renderStreamMessage(outcome.fragments);
            await Promise.allSettled(Array.from(document.querySelectorAll('turbo-stream'), (stream) => stream.renderPromise));
            // Pendant l'attente, la page a pu être quittée, un autre rattrapage a pu partir (onglet caché, puis revenu) ou la page a
            // perdu ses droits : ce résultat-ci n'a plus rien à dire.
            if (this.gone || this.halted || run !== this.catchUps) {
                return;
            }
            this.attempt = 0;
            this.succeeded();
            if (sessionBack) {
                this.renewalDue = false;
                this.renewal?.resume();
            } else if (this.renewalDue) {
                // Le serveur répond : la visite de renouvellement peut partir.
                this.renewalDue = false;
                this.renewal.renew();
            }
        } else if ('gone' === outcome.kind) {
            // Plus de droit (403) ou plus de match (404) : réessayer ne servirait à rien, la page le dit.
            this.halted = true;
            clearTimeout(this.giveUpTimer);
            clearTimeout(this.lostTimer);
            clearTimeout(this.resyncTimer);
            this.giveUpTimer = this.lostTimer = null;
            this.showNotice(403 === outcome.status ? 'forbidden' : 'missing');
            this.setState('stopped');
        } else {
            this.failed();
        }
    }

    // L'état vient d'être appliqué. « live » seulement si le flux est ouvert ; sans source, retour à « unavailable ».
    succeeded() {
        if (!this.source) {
            clearTimeout(this.lostTimer);
            this.lostTimer = null;
            this.setState('unavailable');
        } else if (this.source.hasAttribute('connected')) {
            clearTimeout(this.giveUpTimer);
            clearTimeout(this.lostTimer);
            this.giveUpTimer = this.lostTimer = null;
            this.setState('live');
        }
    }

    failed() {
        if (!this.source) {
            // Seul le filet périodique a échoué : il réessaiera à sa prochaine heure.
            this.startLosing();

            return;
        }
        if (!this.source.hasAttribute('connected')) {
            return;
        }
        this.startLosing();
        this.startGivingUp();
        this.scheduleRetry();
    }

    // Prochain rattrapage après 50 à 100 % du délai de ce rang (Math.random : les tests le remplacent dans la page, rien à régler).
    scheduleRetry() {
        clearTimeout(this.retryTimer);
        const delay = RETRY_DELAYS[Math.min(this.attempt, RETRY_DELAYS.length - 1)];
        ++this.attempt;
        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.catchUp();
        }, delay * (0.5 + Math.random() / 2));
    }

    cancelAttempts() {
        clearTimeout(this.retryTimer);
        this.retryTimer = null;
        this.pending?.abort();
        this.pending = null;
    }

    // --- Le filet : un rattrapage toutes les resyncEvery ms si la page est visible, et au retour de visibilité.
    scheduleResync() {
        if (this.resyncEveryValue > 0) {
            this.resyncTimer = setTimeout(() => this.resync(), this.resyncEveryValue);
        }
    }

    resync() {
        this.scheduleResync();
        if (!document.hidden) {
            this.renewal?.check();
            if (!this.pending && !this.retryTimer) {
                this.catchUp();
            }
        }
    }

    visibilityChanged() {
        if (!document.hidden) {
            this.renewal?.check();
            this.catchUp();
        }
    }

    // --- La copie que Turbo garde de la page (retour arrière, aperçu avant une page déjà visitée). Turbo envoie « turbo:before-cache » juste
    // avant de la cloner (après un tour de boucle) : la copie ne doit rien dire de l'état de la connexion, qui sera périmé quand elle sera
    // montrée. L'événement part aussi quand la page reste affichée (changement d'ancre que Turbo n'intercepte pas) : état et texte sont
    // alors rétablis une fois la copie prise (deux tours : celui de Turbo passe entre les deux). Si la page est quittée, disconnect()
    // est passé et rien n'est rétabli.
    cleanForCache() {
        this.element.removeAttribute('data-live-state');
        if (this.hasStatusTarget) {
            this.statusTarget.replaceChildren();
        }
        this.clearNotice();
        setTimeout(() => setTimeout(() => this.repaint(), 0), 0);
    }

    repaint() {
        if (this.gone) {
            return;
        }
        if (null !== this.state) {
            this.element.dataset.liveState = this.state;
        }
        this.paintStatus();
        if (null !== this.noticeKind) {
            this.showNotice(this.noticeKind);
        }
    }

    // --- Ce que la page dit.
    setState(state) {
        if (state !== this.state) {
            this.state = state;
            this.element.dataset.liveState = state;
        }
        this.paintStatus();
    }

    paintStatus() {
        if (!this.hasStatusTarget) {
            return;
        }
        if ('stopped' === this.state) {
            const link = document.createElement('a');
            link.href = window.location.href;
            // Un vrai rechargement : une visite Turbo vers la même adresse ne referait pas la connexion.
            link.dataset.turbo = 'false';
            link.textContent = 'Recharger la page';
            this.statusTarget.replaceChildren(TEXTS.stopped, ' ', link);
        } else {
            this.statusTarget.textContent = 'live' === this.state && this.sessionExpired ? SESSION_EXPIRED_STATUS : TEXTS[this.state];
        }
    }

    showNotice(kind) {
        if (this.gone || !this.hasSessionTarget) {
            return;
        }
        const notices = {
            expired: 'Votre session a expiré : le panneau de saisie n\'est plus à jour. ',
            forbidden: 'Vous n\'avez plus accès à ce panneau.',
            missing: 'Ce match n\'existe plus.',
        };
        const content = [notices[kind]];
        if ('expired' === kind && this.hasLoginUrlValue) {
            const link = document.createElement('a');
            link.href = this.loginUrlValue;
            link.textContent = 'Se reconnecter';
            content.push(link);
        }
        this.noticeKind = kind;
        this.element.dataset.liveSession = kind;
        this.sessionTarget.replaceChildren(...content);
        this.sessionTarget.hidden = false;
    }

    hideNotice() {
        this.noticeKind = null;
        this.clearNotice();
    }

    // Efface ce que la page montre du message, sans oublier lequel c'était (voir cleanForCache()).
    clearNotice() {
        this.element.removeAttribute('data-live-session');
        if (this.hasSessionTarget) {
            this.sessionTarget.hidden = true;
            this.sessionTarget.replaceChildren();
        }
    }
}

// Le numéro de version d'un élément (un fragment ou la cible qu'il remplace) ; null s'il n'en a pas ou s'il n'est pas un nombre entier.
function versionOf(element) {
    const value = element?.getAttribute('data-version') ?? null;

    return null !== value && /^\d+$/.test(value) ? Number(value) : null;
}
