import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

/*
 * Le direct d'une page : surveille la connexion au hub Mercure, rattrape ce que la page a manqué, et dit la vérité sur l'état.
 *
 * La page contient un <turbo-mercure-stream-source> (écrit par turbo_stream_from()) : Turbo applique les fragments que le hub
 * envoie. Ce contrôleur ajoute ce qui manque, dans cet ordre de règles :
 *  1. un fragment dont la version est inférieure ou égale à celle de l'écran est ignoré ;
 *  2. à chaque connexion au flux (la première comprise), la page redemande l'état actuel et l'applique par la même règle 1 ;
 *  3. quand la connexion tombe, la page le dit ; au bout de giveUpAfter sans retour, elle dit que le direct est interrompu ;
 *  4. si renewAfter > 0, la page se recharge à l'échéance (le jeton de l'arbitre expire), sans gêner une saisie ;
 *  5. à la déconnexion du contrôleur, plus rien ne reste : écouteur, observateur, minuteries, requête en cours.
 *
 * L'état de la connexion se lit par l'attribut « connected » de la source, que l'élément pose à l'ouverture du flux et retire à
 * chaque erreur. Jamais par sa propriété interne « es ».
 *
 * Le texte d'état est écrit ici : sans JavaScript, la page ne prétend pas être en direct.
 */
const TEXTS = {
    connecting: 'Connexion en cours…',
    live: 'En direct',
    lost: 'Connexion perdue, reprise en cours…',
    stopped: 'Direct interrompu.',
};

// Tant que l'arbitre agit (champ ou bouton qui a le focus, envoi ou navigation en cours), le rechargement attend.
const RENEWAL_RETRY_DELAY = 1000;
// Si la visite de rechargement n'a pas remplacé la page (réseau coupé), nouvel essai.
const RENEWAL_FAILED_DELAY = 10000;

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['status', 'session'];
    static values = {
        // L'adresse qui rend l'état actuel, en fragments Turbo Stream.
        stateUrl: String,
        giveUpAfter: { type: Number, default: 30000 },
        // 0 : jamais.
        renewAfter: { type: Number, default: 0 },
        // Où reconnecter l'arbitre quand sa session a expiré (page de l'arbitre seulement).
        loginUrl: String,
    };

    connect() {
        this.gone = false;
        this.state = null;
        this.pending = null;
        this.giveUpTimer = null;
        this.renewTimer = null;
        this.restoreFlashes = null;
        this.source = this.element.querySelector('turbo-mercure-stream-source');

        // Règle 1 : la garde de version.
        this.guard = (event) => this.guardVersion(event);
        document.addEventListener('turbo:before-stream-render', this.guard);

        // Une page montrée par le retour arrière sort de la copie gardée par Turbo, avec l'état et l'attribut « connected » du moment
        // où elle a été quittée. Le serveur n'écrit jamais data-live-state : s'il est là, ils sont périmés. Les retirer ne risque rien :
        // si le flux est vraiment ouvert, la source remet « connected » aussitôt.
        if (this.element.hasAttribute('data-live-state')) {
            this.source?.removeAttribute('connected');
            this.element.removeAttribute('data-live-session');
            if (this.hasSessionTarget) {
                this.sessionTarget.hidden = true;
                this.sessionTarget.replaceChildren();
            }
        }

        this.setState('connecting');
        if (this.source) {
            this.observer = new MutationObserver((records) => this.connectionChanged(records));
            this.observer.observe(this.source, { attributes: true, attributeFilter: ['connected'], attributeOldValue: true });
        }
        if (this.source?.hasAttribute('connected')) {
            this.connected();
        } else {
            this.startGivingUp();
        }

        this.scheduleRenewal();
    }

    disconnect() {
        // Règle 5.
        this.gone = true;
        document.removeEventListener('turbo:before-stream-render', this.guard);
        this.observer?.disconnect();
        this.observer = null;
        clearTimeout(this.giveUpTimer);
        clearTimeout(this.renewTimer);
        this.pending?.abort();
        this.pending = null;
        if (this.restoreFlashes) {
            document.removeEventListener('turbo:before-render', this.restoreFlashes);
            this.restoreFlashes = null;
        }
    }

    // Règle 1. Contrôlé deux fois : à l'arrivée du fragment, puis juste avant son rendu (Turbo attend un affichage entre les deux,
    // pendant lequel un fragment plus récent peut passer devant).
    guardVersion(event) {
        const stream = event.target;
        if (this.isStale(stream)) {
            event.preventDefault();

            return;
        }

        const render = event.detail.render;
        event.detail.render = (element) => (this.isStale(element) ? undefined : render(element));
    }

    isStale(stream) {
        if (!stream.hasAttribute('data-version')) {
            return false;
        }
        const current = document.getElementById(stream.getAttribute('target') ?? '')?.dataset.version;
        if (current === undefined) {
            return false;
        }

        return !(Number(stream.dataset.version) > Number(current));
    }

    // Règles 2 et 3. Plusieurs changements peuvent arriver ensemble : une apparition (oldValue nul) suivie d'une disparition vaut
    // « perdu », une disparition suivie d'une apparition vaut « connecté » (donc un rattrapage : des messages ont pu être manqués).
    connectionChanged(records) {
        const present = this.source.hasAttribute('connected');
        const appeared = records.some((record) => record.oldValue === null);
        if (!present) {
            this.lost();
        } else if (appeared) {
            this.connected();
        }
    }

    connected() {
        this.stopGivingUp();
        this.setState('live');
        this.catchUp();
    }

    lost() {
        if (this.state !== 'stopped') {
            this.setState('lost');
        }
        this.startGivingUp();
    }

    startGivingUp() {
        if (this.giveUpTimer) {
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

    setState(state) {
        if (state === this.state) {
            return;
        }
        this.state = state;
        this.element.dataset.liveState = state;
        if (!this.hasStatusTarget) {
            return;
        }
        if ('stopped' === state) {
            const link = document.createElement('a');
            link.href = window.location.href;
            // Un vrai rechargement : une visite Turbo vers la même adresse ne referait pas la connexion.
            link.dataset.turbo = 'false';
            link.textContent = 'Recharger la page';
            this.statusTarget.replaceChildren(TEXTS.stopped, ' ', link);
        } else {
            this.statusTarget.textContent = TEXTS[state];
        }
    }

    // Règle 2. Une seule demande à la fois : une nouvelle connexion abandonne celle qui court encore et en lance une autre.
    // Ce qui arrive après la déconnexion du contrôleur est ignoré (règle 5).
    async catchUp() {
        if (!this.hasStateUrlValue) {
            return;
        }
        this.pending?.abort();
        const pending = new AbortController();
        this.pending = pending;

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
                this.sessionMayHaveExpired();

                return;
            }
            if (200 !== response.status || !response.headers.get('Content-Type')?.includes('turbo-stream')) {
                // Rien à afficher ; nouvel essai à la prochaine connexion.
                return;
            }
            const fragments = await response.text();
            if (pending.signal.aborted || this.gone) {
                return;
            }
            this.clearSessionNotice();
            Turbo.renderStreamMessage(fragments);
        } catch {
            // Coupure pendant la demande, ou demande abandonnée : nouvel essai à la prochaine connexion.
        } finally {
            if (this.pending === pending) {
                this.pending = null;
            }
        }
    }

    sessionMayHaveExpired() {
        if (this.gone || !this.hasLoginUrlValue || !this.hasSessionTarget) {
            return;
        }
        // La page ne se recharge plus d'elle-même : elle dit pourquoi, et propose de se reconnecter.
        clearTimeout(this.renewTimer);
        this.element.dataset.liveSession = 'expired';
        const link = document.createElement('a');
        link.href = this.loginUrlValue;
        link.textContent = 'Se reconnecter';
        this.sessionTarget.replaceChildren('Votre session a expiré : le panneau de saisie n\'est plus à jour. ', link);
        this.sessionTarget.hidden = false;
    }

    clearSessionNotice() {
        if (!this.hasSessionTarget || this.sessionTarget.hidden) {
            return;
        }
        this.element.removeAttribute('data-live-session');
        this.sessionTarget.hidden = true;
        this.sessionTarget.replaceChildren();
    }

    // Règle 4.
    scheduleRenewal() {
        if (this.renewAfterValue > 0) {
            this.renewTimer = setTimeout(() => this.renew(), this.renewAfterValue);
        }
    }

    renew() {
        if (this.isActing()) {
            this.renewTimer = setTimeout(() => this.renew(), RENEWAL_RETRY_DELAY);

            return;
        }
        this.carryFlashes();
        Turbo.visit(window.location.href, { action: 'replace' });
        // Si la page est remplacée, ce contrôleur se déconnecte et la minuterie disparaît avec lui.
        this.renewTimer = setTimeout(() => this.renew(), RENEWAL_FAILED_DELAY);
    }

    // L'arbitre est en train d'agir : un champ ou un bouton a le focus, un formulaire part, ou une navigation est en cours.
    isActing() {
        if (document.querySelector('[aria-busy="true"]')) {
            return true;
        }
        const active = document.activeElement;

        return !!active && active.matches('input, select, textarea, button, [contenteditable]') && !!active.closest('main');
    }

    // Un message flash n'existe que dans la page où il s'affiche : le serveur le supprime dès qu'il est lu. Le recharger sans lui
    // l'effacerait peut-être avant que l'arbitre ne l'ait lu. Il est donc recopié dans la nouvelle page.
    carryFlashes() {
        if (this.restoreFlashes) {
            document.removeEventListener('turbo:before-render', this.restoreFlashes);
            this.restoreFlashes = null;
        }
        const flashes = Array.from(document.querySelectorAll('main .flash'), (flash) => flash.cloneNode(true));
        if (0 === flashes.length) {
            return;
        }
        this.restoreFlashes = (event) => {
            document.removeEventListener('turbo:before-render', this.restoreFlashes);
            this.restoreFlashes = null;
            event.detail.newBody.querySelector('main')?.prepend(...flashes);
        };
        document.addEventListener('turbo:before-render', this.restoreFlashes);
    }
}
