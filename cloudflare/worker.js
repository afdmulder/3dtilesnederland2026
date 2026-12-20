/**
 * 3DTilesNederland API
 * Version: 0.2.0
 *
 * Features:
 * - Dynamic API key validation using Workers KV
 * - SHA-256 hashed API keys
 * - Origin restrictions per API key
 * - Dataset access restrictions
 * - API key activation and expiration
 * - Private R2 object delivery
 * - CORS support
 */

//--------------------------------------------------
// Generate SHA-256 hash
//--------------------------------------------------

async function sha256(value) {

    const data = new TextEncoder().encode(value);

    const hash = await crypto.subtle.digest(
        "SHA-256",
        data
    );

    return Array.from(new Uint8Array(hash))
        .map(byte => byte.toString(16).padStart(2, "0"))
        .join("");

}

//--------------------------------------------------
// Worker
//--------------------------------------------------

export default {

    async fetch(request, env) {

        const url = new URL(request.url);

        const origin = request.headers.get("Origin");

        //--------------------------------------------------
        // Validate presence of origin
        //--------------------------------------------------

        if (!origin) {

            return new Response("Origin not allowed", {
                status: 403
            });

        }

        //--------------------------------------------------
        // Validate API path
        //--------------------------------------------------

        const parts = url.pathname.split("/");

        if (parts[1] !== "v1" || parts.length < 5) {

            return new Response("Invalid API path", {
                status: 400
            });

        }

        const apiKey = parts[2];
        const dataset = parts[3];
        const objectKey = parts.slice(3).join("/");

        //--------------------------------------------------
        // Validate API key format
        //--------------------------------------------------

        if (!/^[A-Za-z0-9_-]{22}$/.test(apiKey)) {

            return new Response("Invalid API key", {
                status: 401
            });

        }

        //--------------------------------------------------
        // Retrieve API key configuration
        //--------------------------------------------------

        try {

            const keyHash = await sha256(apiKey);

            const keyConfig = await env.API_KEYS.get(
                keyHash,
                "json"
            );

            //--------------------------------------------------
            // Validate API key
            //--------------------------------------------------

            if (!keyConfig || keyConfig.active !== true) {

                return new Response("Invalid API key", {
                    status: 401
                });

            }

            //--------------------------------------------------
            // Validate allowed origins
            //--------------------------------------------------

            if (
                !Array.isArray(keyConfig.allowed_origins) ||
                !keyConfig.allowed_origins.includes(origin)
            ) {

                return new Response("Origin not allowed", {
                    status: 403
                });

            }

            //--------------------------------------------------
            // Configure CORS headers
            //--------------------------------------------------

            const headers = new Headers({

                "Access-Control-Allow-Origin": origin,
                "Access-Control-Allow-Methods":
                    "GET, HEAD, OPTIONS",
                "Access-Control-Allow-Headers":
                    "Content-Type, Range",
                "Access-Control-Expose-Headers":
                    "Content-Length, ETag",
                "Access-Control-Max-Age": "86400",
                "Vary": "Origin",
                "Cache-Control": "no-store"

            });

            //--------------------------------------------------
            // Validate expiration
            //--------------------------------------------------

            if (keyConfig.expires_at != null) {

                const expiresAt = Date.parse(
                    keyConfig.expires_at
                );

                if (
                    !Number.isFinite(expiresAt) ||
                    Date.now() >= expiresAt
                ) {

                    return new Response("API key expired", {
                        status: 403,
                        headers
                    });

                }

            }

            //--------------------------------------------------
            // Validate dataset access
            //--------------------------------------------------

            if (
                !Array.isArray(keyConfig.allowed_datasets) ||
                !keyConfig.allowed_datasets.includes(dataset)
            ) {

                return new Response("Dataset not allowed", {
                    status: 403,
                    headers
                });

            }

            //--------------------------------------------------
            // Handle CORS preflight
            //--------------------------------------------------

            if (request.method === "OPTIONS") {

                return new Response(null, {
                    status: 204,
                    headers
                });

            }

            //--------------------------------------------------
            // Validate request method
            //--------------------------------------------------

            if (!["GET", "HEAD"].includes(request.method)) {

                headers.set("Allow", "GET, HEAD, OPTIONS");

                return new Response("Method not allowed", {
                    status: 405,
                    headers
                });

            }

            //--------------------------------------------------
            // Retrieve object from private R2 bucket
            //--------------------------------------------------

            const object = request.method === "HEAD"
                ? await env.TILESETS_BUCKET.head(objectKey)
                : await env.TILESETS_BUCKET.get(objectKey);

            if (!object) {

                return new Response("Object not found", {
                    status: 404,
                    headers
                });

            }

            //--------------------------------------------------
            // Configure object metadata
            //--------------------------------------------------

            object.writeHttpMetadata(headers);

            headers.set("ETag", object.httpEtag);
            headers.set("Content-Length", String(object.size));
            headers.set("Cache-Control", "no-store");

            //--------------------------------------------------
            // Configure content type
            //--------------------------------------------------

            if (objectKey.endsWith(".json")) {

                headers.set(
                    "Content-Type",
                    "application/json"
                );

            } else if (objectKey.endsWith(".glb")) {

                headers.set(
                    "Content-Type",
                    "model/gltf-binary"
                );

            } else if (
                /\.(b3dm|i3dm|pnts|cmpt|subtree)$/i.test(objectKey)
            ) {

                headers.set(
                    "Content-Type",
                    "application/octet-stream"
                );

            }

            //--------------------------------------------------
            // Return object
            //--------------------------------------------------

            return new Response(
                request.method === "HEAD" ? null : object.body,
                {
                    status: 200,
                    headers
                }
            );

        } catch (error) {

            //--------------------------------------------------
            // Never log API keys or request URLs
            //--------------------------------------------------

            console.error("API request processing failed");

            return new Response("Internal server error", {
                status: 500
            });

        }

    }

};