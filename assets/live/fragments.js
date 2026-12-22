import * as Turbo from '@hotwired/turbo';

/*
 * Les fragments <turbo-stream> : les afficher, et ignorer ceux qui arrivent en retard. Chaque élément remplacé porte un numéro de
 * version (data-version), que le serveur augmente à chaque saisie.
 */

// Affiche des fragments, et attend qu'ils le soient : Turbo les rend un peu plus tard. renderPromise est un champ interne de
// <turbo-stream> (Turbo 8.0.23) : s'il disparaît, l'attente est vide, sans erreur. À revérifier à chaque mise à jour de Turbo
// (testACatchUpAnswering500… le voit).
export async function renderFragments(fragments) {
    Turbo.renderStreamMessage(fragments);
    await Promise.allSettled(Array.from(document.querySelectorAll('turbo-stream'), (stream) => stream.renderPromise));
}

// Pour l'événement « turbo:before-stream-render ». La version est comparée à l'arrivée, puis juste avant le rendu : Turbo attend un
// affichage entre les deux, et un fragment plus récent peut passer devant.
export function skipIfStale(event) {
    if (isStale(event.target)) {
        event.preventDefault();

        return;
    }
    const render = event.detail.render;
    event.detail.render = (stream) => (isStale(stream) ? undefined : render(stream));
}

// En retard : l'écran a une version, et le fragment n'en a pas une plus grande.
function isStale(stream) {
    const current = versionOf(document.getElementById(stream.getAttribute('target') ?? ''));
    if (null === current) {
        return false;
    }
    const incoming = versionOf(stream);

    return null === incoming || incoming <= current;
}

function versionOf(element) {
    const value = element?.getAttribute('data-version') ?? '';

    return /^\d+$/.test(value) ? Number(value) : null;
}
