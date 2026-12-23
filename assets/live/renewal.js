import * as Turbo from '@hotwired/turbo';

/*
 * Le renouvellement de la page de l'arbitre : le jeton Mercure de son cookie expire au bout d'une heure, la page se recharge avant.
 *
 * Deux dates, comparées à Date.now() car une mise en veille suspend les minuteries : « deadline », où la page doit se recharger, et
 * « hardDeadline », où elle n'attend plus la fin d'une saisie. À l'échéance, askServer() redemande l'état ; la visite ne part que de
 * renewIfDue(), appelé quand le serveur a répondu : sans serveur, elle remplacerait la page par une page d'erreur.
 */
const ACTING_RECHECK = 1000;
const FAILED_RECHECK = 10000;

export class Renewal {
    constructor({ after, limit, askServer }) {
        this.askServer = askServer;
        this.deadline = Date.now() + after;
        this.hardDeadline = Date.now() + Math.max(limit, after);
        this.arm(after);
    }

    stop() {
        clearTimeout(this.timer);
        document.removeEventListener('turbo:before-render', this.restoreFlashes);
    }

    // L'échéance est maintenant : la session est revenue, il faut un cookie neuf.
    makeDue() {
        this.deadline = Date.now();
    }

    // Le serveur vient de répondre : recharger si c'est l'heure, sinon y revenir plus tard.
    renewIfDue() {
        const delay = this.delay();
        if (delay > 0) {
            this.arm(delay);

            return;
        }
        this.carryFlashes();
        Turbo.visit(window.location.href, { action: 'replace' });
        // Une visite réussie remplace la page, et cette minuterie s'arrête avec elle. Sinon, tout recommence dans 10 s.
        this.arm(FAILED_RECHECK);
    }

    arm(delay) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            const more = this.delay();
            if (more > 0) {
                this.arm(more);
            } else {
                this.askServer();
            }
        }, delay);
    }

    // Combien de temps attendre encore ; 0 : la page peut se recharger maintenant.
    delay() {
        const now = Date.now();
        if (now < this.deadline) {
            return this.deadline - now;
        }

        return now < this.hardDeadline && isActing() ? ACTING_RECHECK : 0;
    }

    // Le serveur oublie un message flash dès qu'il l'a donné : il est recopié dans la page neuve, sinon il pourrait disparaître avant
    // d'être lu.
    carryFlashes() {
        document.removeEventListener('turbo:before-render', this.restoreFlashes);
        const flashes = Array.from(document.querySelectorAll('main .flash'), (flash) => flash.cloneNode(true));
        this.restoreFlashes = (event) => event.detail.newBody.querySelector('main')?.prepend(...flashes);
        document.addEventListener('turbo:before-render', this.restoreFlashes, { once: true });
    }
}

// Une saisie est en cours : un champ ou un bouton de la page a le focus, un formulaire part, ou une navigation est en cours.
function isActing() {
    const active = document.activeElement;

    return !!document.querySelector('[aria-busy="true"]')
        || (!!active?.closest('main') && active.matches('input, select, textarea, button, [contenteditable]'));
}
