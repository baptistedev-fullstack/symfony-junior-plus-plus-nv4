import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { Renewal } from '../live/renewal.js';

/*
 * Le direct d'une page : surveille la connexion au hub Mercure, rattrape ce que la page a manqué, et dit la vérité sur l'état.
 *
 * La page contient un <turbo-mercure-stream-source> (écrit par turbo_stream_from()) : Turbo applique les fragments que le hub
 * envoie. Ce contrôleur ajoute :
 *  1. la garde de version : un fragment dont la version est inférieure ou égale à celle de l'écran est ignoré ;
 *  2. le rattrapage : à chaque connexion au flux, la page redemande l'état actuel (stateUrl) et l'applique par la même garde.
 *     « En direct » n'est écrit qu'après un rattrapage réussi. Un échec, une réponse illisible ou plus de 5 s : l'état reste
 *     « perdu », nouvel essai après 1, 2, 4, 8 puis 15 s tant que le flux est ouvert ;
 *  3. quand la connexion tombe, la page le dit ; au bout de giveUpAfter sans retour à « En direct », elle dit que le direct est
 *     interrompu. Un rattrapage réussi plus tard remet « En direct » ;
 *  4. le filet : toutes les resyncEvery ms (page visible) et au retour de visibilité, un rattrapage, même sans signe de coupure.
 *     Il couvre une publication refusée par le hub et une connexion morte sans erreur ;
 *  5. le renouvellement de la page de l'arbitre avant l'expiration de son jeton (assets/live/renewal.js).
 *
 * La connexion se lit par l'attribut « connected » de la source, jamais par sa propriété interne « es ».
 * Le texte d'état est écrit ici : sans JavaScript, la page ne prétend pas être en direct.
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
        giveUpAfter: { type: Number, default: 30000 },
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
        this.state = null;
        this.pending = null;
        this.attempt = 0;
        this.giveUpTimer = null;
        this.retryTimer = null;
        this.resyncTimer = null;
        this.renewal = null;
        this.source = this.element.querySelector('turbo-mercure-stream-source');

        this.guard = (event) => this.guardVersion(event);
        document.addEventListener('turbo:before-stream-render', this.guard);
        this.onVisibility = () => this.visibilityChanged();
        document.addEventListener('visibilitychange', this.onVisibility);

        // Une page montrée par le retour arrière sort de la copie gardée par Turbo, avec l'état et l'attribut « connected » du moment
        // où elle a été quittée. Le serveur n'écrit jamais data-live-state : s'il est là, ils sont périmés. Les retirer ne risque rien :
        // si le flux est vraiment ouvert, la source remet « connected » aussitôt.
        if (this.element.hasAttribute('data-live-state')) {
            // Sur la page de l'arbitre, une copie restaurée porte un cookie peut-être périmé : un nouveau chargement, tout de suite.
            if (this.renewAfterValue > 0) {
                this.gone = true;
                Turbo.visit(window.location.href, { action: 'replace' });

                return;
            }
            this.source?.removeAttribute('connected');
            this.hideNotice();
        }

        this.scheduleResync();

        // Sans source (la page de l'arbitre sur un autre hôte que le hub : pas de cookie possible), il n'y a rien à surveiller ni
        // à renouveler. Seul le filet périodique met la page à jour.
        if (!this.source) {
            this.setState('unavailable');

            return;
        }

        this.setState('connecting');
        this.observer = new MutationObserver((records) => this.connectionChanged(records));
        this.observer.observe(this.source, { attributes: true, attributeFilter: ['connected'], attributeOldValue: true });
        this.startGivingUp();
        if (this.renewAfterValue > 0) {
            this.renewal = new Renewal({ after: this.renewAfterValue, limit: this.renewLimitValue });
            this.renewal.start();
        }
        if (this.source.hasAttribute('connected')) {
            this.connected();
        }
    }

    disconnect() {
        this.gone = true;
        document.removeEventListener('turbo:before-stream-render', this.guard);
        document.removeEventListener('visibilitychange', this.onVisibility);
        this.observer?.disconnect();
        this.observer = null;
        clearTimeout(this.giveUpTimer);
        clearTimeout(this.resyncTimer);
        this.cancelAttempts();
        this.renewal?.stop();
        this.renewal = null;
        // Turbo a déjà pris sa copie de la page : ce retrait ne sert qu'à un élément reconnecté, qui doit repartir à neuf.
        this.element.removeAttribute('data-live-state');
    }

    // --- Règle 1 : la garde de version, contrôlée à l'arrivée puis juste avant le rendu (Turbo attend un affichage entre les deux,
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
            this.lost();
        } else if (records.some((record) => record.oldValue === null)) {
            this.connected();
        }
    }

    connected() {
        this.attempt = 0;
        this.catchUp();
    }

    lost() {
        this.cancelAttempts();
        if (this.state !== 'stopped') {
            this.setState('lost');
        }
        this.startGivingUp();
    }

    startGivingUp() {
        if (this.giveUpTimer || this.halted) {
            return;
        }
        this.giveUpTimer = setTimeout(() => {
            this.giveUpTimer = null;
            this.setState('stopped');
        }, this.giveUpAfterValue);
    }

    stopGivingUp() {
        clearTimeout(this.giveUpTimer);
        this.giveUpTimer = null;
    }

    // --- Règle 2 : le rattrapage. Un seul à la fois : un nouveau abandonne l'ancien. Ce qui arrive après la déconnexion du
    // contrôleur ou après l'abandon est ignoré.
    async catchUp() {
        if (!this.hasStateUrlValue || this.halted) {
            return;
        }
        this.renewal?.check();
        this.cancelAttempts();
        const pending = new AbortController();
        this.pending = pending;
        const timeout = setTimeout(() => pending.abort(), ATTEMPT_TIMEOUT);

        let outcome = { kind: 'failed' };
        try {
            const response = await fetch(this.stateUrlValue, {
                signal: pending.signal,
                // Une redirection (session expirée) n'est pas suivie : sa page de connexion ne s'afficherait pas comme un fragment.
                redirect: 'manual',
                credentials: 'same-origin',
                // Un appel de script : Symfony ne retient pas cette adresse comme page d'arrivée après la reconnexion.
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if ('opaqueredirect' === response.type || (response.status >= 300 && response.status < 400)) {
                outcome = { kind: 'redirect' };
            } else if (403 === response.status || 404 === response.status) {
                outcome = { kind: 'gone', status: response.status };
            } else if (200 === response.status && response.headers.get('Content-Type')?.includes('turbo-stream')) {
                outcome = { kind: 'ok', fragments: await response.text() };
            }
        } catch {
            // Coupure, délai dépassé ou demande abandonnée : voir ci-dessous.
        } finally {
            clearTimeout(timeout);
        }
        if (this.gone || this.pending !== pending) {
            return;
        }
        this.pending = null;
        this.settle(outcome);
    }

    settle(outcome) {
        if ('ok' === outcome.kind) {
            const sessionBack = this.sessionExpired;
            this.sessionExpired = false;
            this.hideNotice();
            Turbo.renderStreamMessage(outcome.fragments);
            this.attempt = 0;
            this.succeeded();
            if (sessionBack) {
                this.renewal?.resume();
            }
        } else if ('redirect' === outcome.kind) {
            // Le flux public marche encore, la saisie non : ni « En direct » seul, ni un essai de plus.
            this.sessionExpired = true;
            this.renewal?.suspend();
            this.showNotice('expired');
            this.succeeded();
        } else if ('gone' === outcome.kind) {
            // Plus de droit (403) ou plus de match (404) : réessayer ne servirait à rien, la page le dit.
            this.halted = true;
            this.stopGivingUp();
            clearTimeout(this.resyncTimer);
            this.showNotice(403 === outcome.status ? 'forbidden' : 'missing');
            this.setState('stopped');
        } else {
            this.failed();
        }
    }

    // « En direct » seulement si le flux est ouvert ET que l'état vient d'être rattrapé. Flux fermé : l'état reste « perdu ».
    succeeded() {
        if (this.source?.hasAttribute('connected')) {
            this.stopGivingUp();
            this.setState('live');
        }
    }

    failed() {
        if (!this.source?.hasAttribute('connected')) {
            return;
        }
        if ('live' === this.state || 'connecting' === this.state) {
            this.setState('lost');
            this.startGivingUp();
        }
        const delay = RETRY_DELAYS[Math.min(this.attempt, RETRY_DELAYS.length - 1)];
        ++this.attempt;
        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.catchUp();
        }, delay);
    }

    cancelAttempts() {
        clearTimeout(this.retryTimer);
        this.retryTimer = null;
        this.pending?.abort();
        this.pending = null;
    }

    // --- Règle 4 : le filet.
    scheduleResync() {
        if (this.resyncEveryValue > 0) {
            this.resyncTimer = setTimeout(() => this.resync(), this.resyncEveryValue);
        }
    }

    resync() {
        this.scheduleResync();
        if (!document.hidden && !this.pending && !this.retryTimer) {
            this.catchUp();
        }
    }

    visibilityChanged() {
        if (!document.hidden) {
            this.catchUp();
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
        this.element.dataset.liveSession = kind;
        this.sessionTarget.replaceChildren(...content);
        this.sessionTarget.hidden = false;
    }

    hideNotice() {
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
