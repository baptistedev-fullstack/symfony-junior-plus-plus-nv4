/*
 * Demande au serveur l'état actuel de la page. Ce module ne touche pas à la page : il rend ce que le serveur a répondu.
 *   { access: 'granted', fragments }                      l'état demandé, en fragments Turbo Stream
 *   { access: 'expired', fragments }                      session expirée : l'état PUBLIC du même match, sans le panneau de saisie
 *   { access: 'forbidden' } ou { access: 'missing' }      403 ou 404 : inutile de redemander
 *   null                                                  échec : réseau, délai dépassé, abandon, autre réponse
 */
const TIMEOUT = 5000;
const REFUSALS = { 403: 'forbidden', 404: 'missing' };

export async function requestState({ url, publicUrl, signal }) {
    try {
        const response = await send(url, signal);
        if (isRedirect(response) && publicUrl) {
            return await read(await send(publicUrl, signal), 'expired');
        }

        return await read(response, 'granted');
    } catch {
        return null;
    }
}

function send(url, signal) {
    return fetch(url, {
        signal: AbortSignal.any([signal, AbortSignal.timeout(TIMEOUT)]),
        // Une redirection (session expirée) n'est pas suivie : la page de connexion n'est pas un fragment.
        redirect: 'manual',
        credentials: 'same-origin',
        // Un appel de script : Symfony ne retient pas cette adresse comme page d'arrivée après la reconnexion.
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
}

function isRedirect(response) {
    return 'opaqueredirect' === response.type || (response.status >= 300 && response.status < 400);
}

async function read(response, access) {
    if (response.status in REFUSALS) {
        return { access: REFUSALS[response.status] };
    }
    const isState = 200 === response.status && response.headers.get('Content-Type')?.includes('turbo-stream');

    return isState ? { access, fragments: await response.text() } : null;
}
