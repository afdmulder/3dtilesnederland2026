
/**
 * 3DTilesNederland API
 * Version: 0.3.0
 *
 * Features:
 * - Public DEMO access
 * - Dynamic API key validation using Workers KV
 * - SHA-256 hashed API keys
 * - Origin restrictions per API key
 * - Dataset access restrictions
 * - Mandatory API key expiration
 * - Strict object path validation
 * - Separate DEMO and DATA storage paths
 * - Version-independent dataset URLs
 * - Private R2 object delivery
 * - CORS support
 */

//--------------------------------------------------
// Configuration
//--------------------------------------------------

const DEMO_DATASET = "ommoord";

// Temporary compatibility for existing TEST integrations.
const LEGACY_DATASET = "ommoord";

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
// Validate dataset code
//--------------------------------------------------

function isValidDataset(dataset) {

    return /^[a-z0-9][a-z0-9_-]*$/.test(dataset);

}

//--------------------------------------------------
// Validate object path
//--------------------------------------------------

function isValidObjectPath(parts) {

    if (parts.length === 0) {

        return false;

    }

    return parts.every(part => {

        return (
            part !== "." &&
            part !== ".." &&
            /^[A-Za-z0-9_-][A-Za-z0-9_.-]*$/.test(part)
        );

    });

}

//--------------------------------------------------
// Create CORS headers
//--------------------------------------------------

function createHeaders(origin) {

    return new Headers({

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

}

//--------------------------------------------------
// Deliver object from private R2 bucket
//--------------------------------------------------

async function deliverObject(
    request,
    env,
    objectKey,
    headers
) {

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

        headers.set(
            "Allow",
            "GET, HEAD, OPTIONS"
        );

        return new Response("Method not allowed", {
            status: 405,
            headers
        });

    }

    //--------------------------------------------------
    // Retrieve R2 object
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

    headers.set(
        "Content-Length",
        String(object.size)
    );

    headers.set(
        "Cache-Control",
        "no-store"
    );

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

}

//--------------------------------------------------
// Handle public DEMO request
//--------------------------------------------------

async function handleDemoRequest(
    request,
    env,
    parts
) {

    const headers = createHeaders("*");

    const dataset = parts[2];

    const objectParts = parts.slice(3);

    //--------------------------------------------------
    // Validate DEMO dataset
    //--------------------------------------------------

    if (dataset !== DEMO_DATASET) {

        return new Response("Dataset not allowed", {
            status: 403,
            headers
        });

    }

    //--------------------------------------------------
    // Validate object path
    //--------------------------------------------------

    if (!isValidObjectPath(objectParts)) {

        return new Response("Invalid API path", {
            status: 400,
            headers
        });

    }

    //--------------------------------------------------
    // Construct isolated DEMO object path
    //--------------------------------------------------

    const objectKey =
        `demo/${DEMO_DATASET}/${objectParts.join("/")}`;

    //--------------------------------------------------
    // Deliver public DEMO object
    //--------------------------------------------------

    return await deliverObject(
        request,
        env,
        objectKey,
        headers
    );

}

//--------------------------------------------------
// Handle authenticated DATA request
//--------------------------------------------------

async function handleDataRequest(
    request,
    env,
    parts
) {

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

    if (parts.length < 5) {

        return new Response("Invalid API path", {
            status: 400
        });

    }

    const apiKey = parts[2];

    const dataset = parts[3];

    const objectParts = parts.slice(4);

    //--------------------------------------------------
    // Validate API key format
    //--------------------------------------------------

    if (!/^[A-Za-z0-9_-]{22}$/.test(apiKey)) {

        return new Response("Invalid API key", {
            status: 401
        });

    }

    //--------------------------------------------------
    // Validate dataset and object path
    //--------------------------------------------------

    if (
        !isValidDataset(dataset) ||
        dataset === "demo" ||
        !isValidObjectPath(objectParts)
    ) {

        return new Response("Invalid API path", {
            status: 400
        });

    }

    //--------------------------------------------------
    // Retrieve API key configuration
    //--------------------------------------------------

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

    const headers = createHeaders(origin);

    //--------------------------------------------------
    // Validate mandatory expiration
    //--------------------------------------------------

    const expiresAt =
        typeof keyConfig.expires_at === "string"
            ? Date.parse(keyConfig.expires_at)
            : NaN;

    if (
        !Number.isFinite(expiresAt) ||
        Date.now() >= expiresAt
    ) {

        return new Response("API key expired", {
            status: 403,
            headers
        });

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
    // Construct R2 object path
    //--------------------------------------------------

    const objectKey = dataset === LEGACY_DATASET

        ? `${dataset}/${objectParts.join("/")}`

        : `${dataset}/current/${objectParts.join("/")}`;

    //--------------------------------------------------
    // Deliver authenticated DATA object
    //--------------------------------------------------

    return await deliverObject(
        request,
        env,
        objectKey,
        headers
    );

}

//--------------------------------------------------
// Worker
//--------------------------------------------------

export default {

    async fetch(request, env) {

        const url = new URL(request.url);

        const parts = url.pathname.split("/");

        try {

            //--------------------------------------------------
            // Public DEMO route
            //--------------------------------------------------

            if (parts[1] === "demo") {

                return await handleDemoRequest(
                    request,
                    env,
                    parts
                );

            }

            //--------------------------------------------------
            // Authenticated DATA route
            //--------------------------------------------------

            if (parts[1] === "v1") {

                return await handleDataRequest(
                    request,
                    env,
                    parts
                );

            }

            //--------------------------------------------------
            // Reject unknown route
            //--------------------------------------------------

            return new Response("Invalid API path", {
                status: 400
            });

        } catch (error) {

            //--------------------------------------------------
            // Never log API keys or request URLs
            //--------------------------------------------------

            console.error(
                "API request processing failed"
            );

            return new Response("Internal server error", {
                status: 500
            });

        }

    }

};
