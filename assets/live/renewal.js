import * as Turbo from '@hotwired/turbo';

/*
 * Le renouvellement de la page de l'arbitre : le jeton Mercure de son cookie expire (une heure), la page se recharge avant.
 *
 * L'échéance est une date (Date.now()), pas seulement une minuterie : une mise en veille peut suspendre les minuteries. Elle est donc
 * revérifiée par check(), que le contrôleur appelle au filet périodique et au retour de visibilité de la page.
 * À l'échéance, check() attend la fin d'une saisie (un champ ou un bouton a le focus, un formulaire part), mais pas au-delà de la
 * limite, placée avant l'expiration du jeton. Puis il appelle « due » : le contrôleur redemande l'état, et ne lance renew() que
 * si le serveur a répondu (une visite Turbo sans serveur remplacerait la page par une page d'erreur). renew() revoit le focus et la
 * limite une dernière fois : une saisie a pu commencer pendant l'attente de la réponse.
 */
const ACTING_RECHECK = 1000;
const FAILED_RECHECK = 10000;

export class Renewal {
    constructor({ after, limit, due }) {
        this.after = after;
        this.due = due;
        this.limit = Math.max(limit, after);
        this.timer = null;
        this.restoreFlashes = null;
        this.suspended = false;
    }

    start() {
        const now = Date.now();
        this.deadline = now + this.after;
        this.hardDeadline = now + this.limit;
        this.arm(this.after);
    }

    stop() {
        clearTimeout(this.timer);
        this.timer = null;
        if (this.restoreFlashes) {
            document.removeEventListener('turbo:before-render', this.restoreFlashes);
            this.restoreFlashes = null;
        }
    }

    // La session a expiré : recharger montrerait la page de connexion à la place du panneau.
    suspend() {
        this.suspended = true;
        clearTimeout(this.timer);
    }

    // La session est revenue (l'arbitre s'est reconnecté ailleurs) : le serveur vient de répondre, un cookie neuf tout de suite.
    // L'échéance est ramenée à maintenant : si une saisie est en cours, renew() réessaie chaque seconde, et check() (qui le rappelle
    // par « due ») ne doit pas conclure que l'échéance d'origine, dans cinquante minutes, n'est pas encore là.
    resume() {
        this.suspended = false;
        this.deadline = Date.now();
        this.renew();
    }

    check() {
        if (this.suspended) {
            return;
        }
        const now = Date.now();
        if (now < this.deadline) {
            this.arm(this.deadline - now);
        } else if (this.isActing() && now < this.hardDeadline) {
            this.arm(ACTING_RECHECK);
        } else {
            this.due();
        }
    }

    arm(delay) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.check(), delay);
    }

    // Appelé quand le serveur vient de répondre. Une saisie a pu commencer pendant l'attente de cette réponse : le focus et le plafond
    // sont donc revus ici, juste avant la visite. Sinon, un nouvel essai dans une seconde.
    renew() {
        if (this.isActing() && Date.now() < this.hardDeadline) {
            this.arm(ACTING_RECHECK);

            return;
        }
        this.carryFlashes();
        Turbo.visit(window.location.href, { action: 'replace' });
        // Si la page est remplacée, le contrôleur se déconnecte et la minuterie disparaît avec lui. Sinon, au bout de 10 s,
        // check() rappelle « due » : l'état est redemandé, puis la visite recommence.
        this.arm(FAILED_RECHECK);
    }

    // Un champ ou un bouton de la page a le focus, un formulaire part, ou une navigation est en cours.
    isActing() {
        if (document.querySelector('[aria-busy="true"]')) {
            return true;
        }
        const active = document.activeElement;

        return !!active && active.matches('input, select, textarea, button, [contenteditable]') && !!active.closest('main');
    }

    // Un message flash n'existe que dans la page où il s'affiche : le serveur le supprime dès qu'il est lu. Le recharger sans lui
    // l'effacerait peut-être avant qu'il soit lu. Il est donc recopié dans la nouvelle page.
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
