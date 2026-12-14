// 3DTilesNederland API — v0.2.0
// Hash the browser-facing API key before looking up its permissions.
async function sha256(value) {
    const data = new TextEncoder().encode(value);
    const hash = await crypto.subtle.digest('SHA-256', data);
    return Array.from(new Uint8Array(hash)).map(byte => byte.toString(16).padStart(2, '0')).join('');
}

export default {
    async fetch(request, env) {
        const url = new URL(request.url);
        const origin = request.headers.get('Origin');
        if (!origin) return new Response('Origin not allowed', { status: 403 });

        // Preserve the key in the path for relative tile references.
        const parts = url.pathname.split('/');
        if (parts[1] !== 'v1' || parts.length < 5) return new Response('Invalid API path', { status: 400 });
        const apiKey = parts[2];
        const dataset = parts[3];
        const objectKey = parts.slice(3).join('/');
        if (!/^[A-Za-z0-9_-]{22}$/.test(apiKey)) return new Response('Invalid API key', { status: 401 });

        try {
            const keyHash = await sha256(apiKey);
            const keyConfig = await env.API_KEYS.get(keyHash, 'json');
            if (!keyConfig || keyConfig.active !== true) return new Response('Invalid API key', { status: 401 });
            if (!Array.isArray(keyConfig.allowed_origins) || !keyConfig.allowed_origins.includes(origin)) return new Response('Origin not allowed', { status: 403 });

            const headers = new Headers({
                'Access-Control-Allow-Origin': origin,
                'Access-Control-Allow-Methods': 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Headers': 'Content-Type, Range',
                'Access-Control-Expose-Headers': 'Content-Length, ETag',
                'Access-Control-Max-Age': '86400',
                'Vary': 'Origin',
                'Cache-Control': 'no-store'
            });
            if (keyConfig.expires_at != null) {
                const expiresAt = Date.parse(keyConfig.expires_at);
                if (!Number.isFinite(expiresAt) || Date.now() >= expiresAt) return new Response('API key expired', { status: 403, headers });
            }
            if (!Array.isArray(keyConfig.allowed_datasets) || !keyConfig.allowed_datasets.includes(dataset)) return new Response('Dataset not allowed', { status: 403, headers });
            if (request.method === 'OPTIONS') return new Response(null, { status: 204, headers });
            if (!['GET', 'HEAD'].includes(request.method)) {
                headers.set('Allow', 'GET, HEAD, OPTIONS');
                return new Response('Method not allowed', { status: 405, headers });
            }

            // Access private storage only after authorization succeeds.
            const object = request.method === 'HEAD' ? await env.TILESETS_BUCKET.head(objectKey) : await env.TILESETS_BUCKET.get(objectKey);
            if (!object) return new Response('Object not found', { status: 404, headers });
            object.writeHttpMetadata(headers);
            headers.set('ETag', object.httpEtag);
            headers.set('Content-Length', String(object.size));
            headers.set('Cache-Control', 'no-store');
            if (objectKey.endsWith('.json')) headers.set('Content-Type', 'application/json');
            else if (objectKey.endsWith('.glb')) headers.set('Content-Type', 'model/gltf-binary');
            else if (/\.(b3dm|i3dm|pnts|cmpt|subtree)$/i.test(objectKey)) headers.set('Content-Type', 'application/octet-stream');
            return new Response(request.method === 'HEAD' ? null : object.body, { status: 200, headers });
        } catch (error) {
            // Never log the request URL or API key.
            console.error('API request processing failed');
            return new Response('Internal server error', { status: 500 });
        }
    }
};
