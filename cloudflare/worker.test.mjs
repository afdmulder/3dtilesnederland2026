import test from "node:test";
import assert from "node:assert/strict";
import { createHash } from "node:crypto";

import worker from "./worker.js";

//--------------------------------------------------
// Test configuration
//--------------------------------------------------

const scope = process.env.WORKER_TEST_SCOPE ?? "local";
assert.ok(["local", "test"].includes(scope), "Invalid Worker test scope");
const BASE_URL = scope === "local" ? "https://api-local.3dtiles.nl" : "https://api-test.3dtiles.nl";

const API_KEY = "abcdefghijklmnopqrstuv";

const API_KEY_HASH = createHash("sha256")
    .update(API_KEY)
    .digest("hex");

const ORIGIN = "https://sandcastle.cesium.com";

const DEFAULT_CONFIG = {
    account_id: 1,
    api_key_id: "550e8400-e29b-41d4-a716-446655440000",
    sync_version: 1,
    active: true,
    allowed_origins: [ORIGIN],
    allowed_datasets: ["ommoord"],
    expires_at: "2099-01-01T00:00:00Z"
};

//--------------------------------------------------
// Create mock Cloudflare environment
//--------------------------------------------------

function createEnvironment(options = {}) {

    const calls = {
        kv: [],
        get: [],
        head: []
    };

    const config = {
        ...structuredClone(DEFAULT_CONFIG),
        ...options.config
    };

    const body = '{"asset":{"version":"1.1"}}';

    const object = {
        body,
        size: Buffer.byteLength(body),
        httpEtag: '"test-etag"',

        writeHttpMetadata(headers) {
            headers.set(
                "Content-Type",
                "application/octet-stream"
            );
            headers.set(
                "Cache-Control",
                "public, max-age=3600"
            );
        }
    };

    const env = {

        API_KEYS: {

            async get(key, type) {

                calls.kv.push({ key, type });

                if (options.kvError) {
                    throw new Error("Simulated KV error");
                }

                if (
                    key !== API_KEY_HASH ||
                    options.missingKey
                ) {
                    return null;
                }

                return config;
            }
        },

        TILESETS_BUCKET: {

            async get(key) {

                calls.get.push(key);

                if (options.r2Error) {
                    throw new Error("Simulated R2 error");
                }

                return options.missingObject
                    ? null
                    : object;
            },

            async head(key) {

                calls.head.push(key);

                if (options.r2Error) {
                    throw new Error("Simulated R2 error");
                }

                return options.missingObject
                    ? null
                    : object;
            }
        }
    };

    return { env, calls, body, object };
}

//--------------------------------------------------
// Execute Worker request
//--------------------------------------------------

async function request(options = {}) {

    const mock = createEnvironment(options);

    const headers = new Headers();

    const origin = options.origin === undefined
        ? ORIGIN
        : options.origin;

    if (origin !== null) {
        headers.set("Origin", origin);
    }

    const path = options.path ??
        `/v1/${options.key ?? API_KEY}/ommoord/tileset.json`;

    const response = await worker.fetch(
        new Request(`${BASE_URL}${path}`, {
            method: options.method ?? "GET",
            headers
        }),
        mock.env
    );

    return { response, ...mock };
}

//--------------------------------------------------
// Validate rejected request
//--------------------------------------------------

async function assertRejected(options, status, message) {

    const { response, calls } = await request(options);

    assert.equal(response.status, status);
    assert.equal(await response.text(), message);

    assert.equal(calls.get.length, 0);
    assert.equal(calls.head.length, 0);

    return { response, calls };
}

//--------------------------------------------------
// API key validation
//--------------------------------------------------

test("Valid API key returns 200", async () => {

    const { response } = await request();

    assert.equal(response.status, 200);
});

test("API key is hashed before KV lookup", async () => {

    const { calls } = await request();

    assert.deepEqual(calls.kv, [{
        key: API_KEY_HASH,
        type: "json"
    }]);
});

test("Missing API key returns 401", async () => {

    await assertRejected(
        { missingKey: true },
        401,
        "Invalid API key"
    );
});

test("Unknown API key returns 401", async () => {

    await assertRejected(
        { key: "ABCDEFGHIJKLMNOPQRSTUV" },
        401,
        "Invalid API key"
    );
});

test("Invalid API key format returns 401", async () => {

    const { calls } = await assertRejected(
        { key: "invalid" },
        401,
        "Invalid API key"
    );

    assert.equal(calls.kv.length, 0);
});

test("Inactive API key returns 401", async () => {

    await assertRejected(
        { config: { active: false } },
        401,
        "Invalid API key"
    );
});

test("Non-boolean active value returns 401", async () => {

    await assertRejected(
        { config: { active: 1 } },
        401,
        "Invalid API key"
    );
});

//--------------------------------------------------
// API path validation
//--------------------------------------------------

test("Invalid API version returns 400", async () => {

    const { calls } = await assertRejected(
        { path: `/v2/${API_KEY}/ommoord/tileset.json` },
        400,
        "Invalid API path"
    );

    assert.equal(calls.kv.length, 0);
});

test("Incomplete API path returns 400", async () => {

    await assertRejected(
        { path: `/v1/${API_KEY}/ommoord` },
        400,
        "Invalid API path"
    );
});

//--------------------------------------------------
// Origin validation
//--------------------------------------------------

test("Missing origin returns 403", async () => {

    const { calls } = await assertRejected(
        { origin: null },
        403,
        "Origin not allowed"
    );

    assert.equal(calls.kv.length, 0);
});

test("Forbidden origin returns 403", async () => {

    await assertRejected(
        { origin: "https://3dcitytour.nl" },
        403,
        "Origin not allowed"
    );
});

test("Forbidden localhost returns 403", async () => {

    await assertRejected(
        { origin: "http://localhost:5173" },
        403,
        "Origin not allowed"
    );
});

test("Empty origin list returns 403", async () => {

    await assertRejected(
        { config: { allowed_origins: [] } },
        403,
        "Origin not allowed"
    );
});

test("Invalid origin configuration returns 403", async () => {

    await assertRejected(
        { config: { allowed_origins: ORIGIN } },
        403,
        "Origin not allowed"
    );
});

//--------------------------------------------------
// API key expiration
//--------------------------------------------------

test("Expired API key returns 403", async () => {

    await assertRejected(
        {
            config: {
                expires_at: "2000-01-01T00:00:00Z"
            }
        },
        403,
        "API key expired"
    );
});

test("Invalid expiration returns 403", async () => {

    await assertRejected(
        { config: { expires_at: "invalid" } },
        403,
        "API key expired"
    );
});

test("Null expiration returns 403", async () => {

    await assertRejected(
        { config: { expires_at: null } },
        403,
        "API key expired"
    );

});

test("Missing expiration returns 403", async () => {

    await assertRejected(
        { config: { expires_at: undefined } },
        403,
        "API key expired"
    );

});

//--------------------------------------------------
// Dataset access
//--------------------------------------------------

test("Forbidden dataset returns 403", async () => {

    await assertRejected(
        { path: `/v1/${API_KEY}/gebouwen/tileset.json` },
        403,
        "Dataset not allowed"
    );
});

test("Empty dataset list returns 403", async () => {

    await assertRejected(
        { config: { allowed_datasets: [] } },
        403,
        "Dataset not allowed"
    );
});

test("Invalid dataset configuration returns 403", async () => {

    await assertRejected(
        { config: { allowed_datasets: "ommoord" } },
        403,
        "Dataset not allowed"
    );
});

//--------------------------------------------------
// HTTP methods
//--------------------------------------------------

test("GET retrieves the correct R2 object", async () => {

    const { response, calls, body } = await request();

    assert.equal(response.status, 200);
    assert.equal(await response.text(), body);

    assert.deepEqual(calls.get, [
        "ommoord/tileset.json"
    ]);

    assert.equal(calls.head.length, 0);
});

test("HEAD retrieves metadata without a body", async () => {

    const { response, calls, object } = await request({
        method: "HEAD"
    });

    assert.equal(response.status, 200);
    assert.equal(response.body, null);

    assert.equal(
        response.headers.get("Content-Length"),
        String(object.size)
    );

    assert.deepEqual(calls.head, [
        "ommoord/tileset.json"
    ]);

    assert.equal(calls.get.length, 0);
});

test("OPTIONS returns 204 without accessing R2", async () => {

    const { response, calls } = await request({
        method: "OPTIONS"
    });

    assert.equal(response.status, 204);
    assert.equal(response.body, null);
    assert.equal(calls.get.length, 0);
    assert.equal(calls.head.length, 0);
});

test("OPTIONS requires a valid API key", async () => {

    await assertRejected(
        {
            method: "OPTIONS",
            missingKey: true
        },
        401,
        "Invalid API key"
    );
});

test("OPTIONS requires dataset access", async () => {

    await assertRejected(
        {
            method: "OPTIONS",
            config: { allowed_datasets: [] }
        },
        403,
        "Dataset not allowed"
    );
});

for (const method of ["POST", "PUT", "PATCH", "DELETE"]) {

    test(`${method} returns 405`, async () => {

        const { response } = await assertRejected(
            { method },
            405,
            "Method not allowed"
        );

        assert.equal(
            response.headers.get("Allow"),
            "GET, HEAD, OPTIONS"
        );
    });
}

//--------------------------------------------------
// CORS and cache headers
//--------------------------------------------------

test("Successful response contains CORS headers", async () => {

    const { response } = await request();

    const expected = {
        "Access-Control-Allow-Origin": ORIGIN,
        "Access-Control-Allow-Methods": "GET, HEAD, OPTIONS",
        "Access-Control-Allow-Headers": "Content-Type, Range",
        "Access-Control-Expose-Headers": "Content-Length, ETag",
        "Access-Control-Max-Age": "86400",
        "Vary": "Origin"
    };

    for (const [name, value] of Object.entries(expected)) {

        assert.equal(response.headers.get(name), value);
    }
});

test("Forbidden origin receives no CORS permission", async () => {

    const { response } = await request({
        origin: "https://example.com"
    });

    assert.equal(response.status, 403);

    assert.equal(
        response.headers.get("Access-Control-Allow-Origin"),
        null
    );
});

test("Cache-Control overrides R2 metadata", async () => {

    const { response } = await request();

    assert.equal(
        response.headers.get("Cache-Control"),
        "no-store"
    );
});

test("R2 ETag and Content-Length are preserved", async () => {

    const { response, object } = await request();

    assert.equal(
        response.headers.get("ETag"),
        object.httpEtag
    );

    assert.equal(
        response.headers.get("Content-Length"),
        String(object.size)
    );
});

//--------------------------------------------------
// Content types
//--------------------------------------------------

const contentTypes = {
    json: "application/json",
    glb: "model/gltf-binary",
    b3dm: "application/octet-stream",
    i3dm: "application/octet-stream",
    pnts: "application/octet-stream",
    cmpt: "application/octet-stream",
    subtree: "application/octet-stream"
};

for (const [extension, contentType] of Object.entries(contentTypes)) {

    test(`Correct content type for .${extension}`, async () => {

        const { response } = await request({
            path: `/v1/${API_KEY}/ommoord/test.${extension}`
        });

        assert.equal(response.status, 200);

        assert.equal(
            response.headers.get("Content-Type"),
            contentType
        );
    });
}

//--------------------------------------------------
// R2 object paths
//--------------------------------------------------

test("Nested subtree path is preserved", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/ommoord/subtrees/0_0_0.subtree`
    });

    assert.equal(response.status, 200);

    assert.deepEqual(calls.get, [
        "ommoord/subtrees/0_0_0.subtree"
    ]);
});

test("Missing R2 object returns 404", async () => {

    const { response } = await request({
        missingObject: true
    });

    assert.equal(response.status, 404);
    assert.equal(await response.text(), "Object not found");
});

test("Missing R2 HEAD object returns 404", async () => {

    const { response } = await request({
        method: "HEAD",
        missingObject: true
    });

    assert.equal(response.status, 404);
});

//--------------------------------------------------
// Error handling
//--------------------------------------------------

test("KV failure returns a generic 500 response", async () => {

    await assertRejected(
        { kvError: true },
        500,
        "Internal server error"
    );
});

test("R2 GET failure returns a generic 500 response", async () => {

    const { response } = await request({
        r2Error: true
    });

    assert.equal(response.status, 500);

    assert.equal(
        await response.text(),
        "Internal server error"
    );
});

test("R2 HEAD failure returns a generic 500 response", async () => {

    const { response } = await request({
        method: "HEAD",
        r2Error: true
    });

    assert.equal(response.status, 500);

    assert.equal(
        await response.text(),
        "Internal server error"
    );
});

//--------------------------------------------------
// Public DEMO access
//--------------------------------------------------

test("DEMO GET without origin or API key returns 200", async () => {

    const { response, calls, body } = await request({
        path: "/demo/ommoord/tileset.json",
        origin: null
    });

    assert.equal(response.status, 200);
    assert.equal(await response.text(), body);

    assert.equal(calls.kv.length, 0);

    assert.deepEqual(calls.get, [
        "demo/ommoord/tileset.json"
    ]);

    assert.equal(calls.head.length, 0);

});

test("DEMO allows any origin", async () => {

    const { response, calls } = await request({
        path: "/demo/ommoord/tileset.json",
        origin: "https://example.com"
    });

    assert.equal(response.status, 200);

    assert.equal(
        response.headers.get("Access-Control-Allow-Origin"),
        "*"
    );

    assert.equal(calls.kv.length, 0);

});

test("DEMO works without KV availability", async () => {

    const { response, calls } = await request({
        path: "/demo/ommoord/tileset.json",
        kvError: true
    });

    assert.equal(response.status, 200);
    assert.equal(calls.kv.length, 0);

});

test("DEMO HEAD returns metadata without body", async () => {

    const { response, calls, object } = await request({
        path: "/demo/ommoord/tileset.json",
        method: "HEAD",
        origin: null
    });

    assert.equal(response.status, 200);
    assert.equal(response.body, null);

    assert.equal(
        response.headers.get("Content-Length"),
        String(object.size)
    );

    assert.deepEqual(calls.head, [
        "demo/ommoord/tileset.json"
    ]);

    assert.equal(calls.kv.length, 0);
    assert.equal(calls.get.length, 0);

});

test("DEMO OPTIONS returns 204 without KV or R2", async () => {

    const { response, calls } = await request({
        path: "/demo/ommoord/tileset.json",
        method: "OPTIONS"
    });

    assert.equal(response.status, 204);
    assert.equal(response.body, null);

    assert.equal(
        response.headers.get("Access-Control-Allow-Origin"),
        "*"
    );

    assert.equal(calls.kv.length, 0);
    assert.equal(calls.get.length, 0);
    assert.equal(calls.head.length, 0);

});

test("DEMO rejects POST", async () => {

    const { response, calls } = await assertRejected(
        {
            path: "/demo/ommoord/tileset.json",
            method: "POST"
        },
        405,
        "Method not allowed"
    );

    assert.equal(
        response.headers.get("Allow"),
        "GET, HEAD, OPTIONS"
    );

    assert.equal(calls.kv.length, 0);

});

test("DEMO rejects paid dataset access", async () => {

    const { calls } = await assertRejected(
        { path: "/demo/buildings_nl/tileset.json" },
        403,
        "Dataset not allowed"
    );

    assert.equal(calls.kv.length, 0);

});

test("DEMO rejects unknown dataset", async () => {

    const { calls } = await assertRejected(
        { path: "/demo/unknown/tileset.json" },
        403,
        "Dataset not allowed"
    );

    assert.equal(calls.kv.length, 0);

});

test("DEMO preserves nested subtree path", async () => {

    const { response, calls } = await request({
        path: "/demo/ommoord/subtrees/0_0_0.subtree"
    });

    assert.equal(response.status, 200);

    assert.deepEqual(calls.get, [
        "demo/ommoord/subtrees/0_0_0.subtree"
    ]);

    assert.equal(calls.kv.length, 0);

});

test("DEMO returns 404 for missing R2 object", async () => {

    const { response, calls } = await request({
        path: "/demo/ommoord/tileset.json",
        missingObject: true
    });

    assert.equal(response.status, 404);
    assert.equal(await response.text(), "Object not found");
    assert.equal(calls.kv.length, 0);

});

test("DEMO response uses no-store cache policy", async () => {

    const { response } = await request({
        path: "/demo/ommoord/tileset.json"
    });

    assert.equal(
        response.headers.get("Cache-Control"),
        "no-store"
    );

});

test("DEMO R2 failure returns generic 500 response", async () => {

    const { response, calls } = await request({
        path: "/demo/ommoord/tileset.json",
        r2Error: true
    });

    assert.equal(response.status, 500);

    assert.equal(
        await response.text(),
        "Internal server error"
    );

    assert.equal(calls.kv.length, 0);

});

//--------------------------------------------------
// Authenticated DATA access
//--------------------------------------------------

const paidDatasets = [
    "buildings_nl",
    "trees_nl",
    "streetlights_nl",
    "forests_nl"
];

for (const dataset of paidDatasets) {

    test(`DATA GET maps ${dataset} to current`, async () => {

        const { response, calls } = await request({
            path: `/v1/${API_KEY}/${dataset}/tileset.json`,
            config: {
                allowed_datasets: [dataset]
            }
        });

        assert.equal(response.status, 200);

        assert.deepEqual(calls.get, [
            `${dataset}/current/tileset.json`
        ]);

        assert.equal(calls.kv.length, 1);
        assert.equal(calls.head.length, 0);

    });

    test(`DATA rejects unauthorized ${dataset}`, async () => {

        await assertRejected(
            {
                path: `/v1/${API_KEY}/${dataset}/tileset.json`
            },
            403,
            "Dataset not allowed"
        );

    });

}

//--------------------------------------------------
// DATA object mapping
//--------------------------------------------------

test("DATA preserves nested content path", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/buildings_nl/content/0_0_0.glb`,
        config: {
            allowed_datasets: ["buildings_nl"]
        }
    });

    assert.equal(response.status, 200);

    assert.deepEqual(calls.get, [
        "buildings_nl/current/content/0_0_0.glb"
    ]);

});

test("DATA preserves nested subtree path", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/trees_nl/subtrees/0_0_0.subtree`,
        config: {
            allowed_datasets: ["trees_nl"]
        }
    });

    assert.equal(response.status, 200);

    assert.deepEqual(calls.get, [
        "trees_nl/current/subtrees/0_0_0.subtree"
    ]);

});

test("DATA HEAD maps dataset to current", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/forests_nl/tileset.json`,
        method: "HEAD",
        config: {
            allowed_datasets: ["forests_nl"]
        }
    });

    assert.equal(response.status, 200);
    assert.equal(response.body, null);

    assert.deepEqual(calls.head, [
        "forests_nl/current/tileset.json"
    ]);

    assert.equal(calls.get.length, 0);

});

test("DATA OPTIONS does not access R2", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/streetlights_nl/tileset.json`,
        method: "OPTIONS",
        config: {
            allowed_datasets: ["streetlights_nl"]
        }
    });

    assert.equal(response.status, 204);
    assert.equal(calls.kv.length, 1);
    assert.equal(calls.get.length, 0);
    assert.equal(calls.head.length, 0);

});

//--------------------------------------------------
// Multiple dataset permissions
//--------------------------------------------------

test("DATA key supports multiple authorized datasets", async () => {

    for (const dataset of paidDatasets) {

        const { response, calls } = await request({
            path: `/v1/${API_KEY}/${dataset}/tileset.json`,
            config: {
                allowed_datasets: paidDatasets
            }
        });

        assert.equal(response.status, 200);

        assert.deepEqual(calls.get, [
            `${dataset}/current/tileset.json`
        ]);

    }

});

test("DATA key cannot access another dataset", async () => {

    await assertRejected(
        {
            path: `/v1/${API_KEY}/forests_nl/tileset.json`,
            config: {
                allowed_datasets: [
                    "buildings_nl",
                    "trees_nl"
                ]
            }
        },
        403,
        "Dataset not allowed"
    );

});

//--------------------------------------------------
// Legacy Ommoord compatibility
//--------------------------------------------------

test("Legacy Ommoord mapping remains unchanged", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/ommoord/tileset.json`
    });

    assert.equal(response.status, 200);

    assert.deepEqual(calls.get, [
        "ommoord/tileset.json"
    ]);

});

//--------------------------------------------------
// DEMO and DATA isolation
//--------------------------------------------------

test("DATA route rejects reserved DEMO prefix", async () => {

    const { calls } = await assertRejected(
        {
            path: `/v1/${API_KEY}/demo/ommoord/tileset.json`,
            config: {
                allowed_datasets: ["demo"]
            }
        },
        400,
        "Invalid API path"
    );

    assert.equal(calls.kv.length, 0);

});

//--------------------------------------------------
// Invalid object paths
//--------------------------------------------------

const invalidObjectPaths = [
    "",
    "/tileset.json",
    "content//test.glb",
    "content/",
    "content/%2Ftest.glb",
    "content/%5Ctest.glb",
    "content/%252e%252e/test.glb",
    "content/test%20file.glb",
    "content/.hidden",
    "content/test%00.glb"
];

for (const objectPath of invalidObjectPaths) {

    test(`DEMO rejects invalid path: ${objectPath}`, async () => {

        const { calls } = await assertRejected(
            {
                path: `/demo/ommoord/${objectPath}`
            },
            400,
            "Invalid API path"
        );

        assert.equal(calls.kv.length, 0);

    });

    test(`DATA rejects invalid path: ${objectPath}`, async () => {

        const { calls } = await assertRejected(
            {
                path: `/v1/${API_KEY}/buildings_nl/${objectPath}`,
                config: {
                    allowed_datasets: ["buildings_nl"]
                }
            },
            400,
            "Invalid API path"
        );

        assert.equal(calls.kv.length, 0);

    });

}

//--------------------------------------------------
// Invalid dataset codes
//--------------------------------------------------

const invalidDatasetCodes = [
    "Buildings_nl",
    "_buildings",
    "buildings.nl",
    "buildings%2Fnl",
    "buildings%20nl"
];

for (const dataset of invalidDatasetCodes) {

    test(`DATA rejects invalid dataset code: ${dataset}`, async () => {

        const { calls } = await assertRejected(
            {
                path: `/v1/${API_KEY}/${dataset}/tileset.json`,
                config: {
                    allowed_datasets: [dataset]
                }
            },
            400,
            "Invalid API path"
        );

        assert.equal(calls.kv.length, 0);

    });

}

//--------------------------------------------------
// Storage prefix isolation
//--------------------------------------------------

test("DEMO cannot escape into paid dataset", async () => {

    await assertRejected(
        {
            path: "/demo/ommoord/../../buildings_nl/current/tileset.json"
        },
        400,
        "Invalid API path"
    );

});

test("DEMO cannot access another dataset using parent segments", async () => {

    await assertRejected(
        {
            path: "/demo/ommoord/../buildings_nl/tileset.json"
        },
        403,
        "Dataset not allowed"
    );

});

test("DATA cannot access another dataset using parent segments", async () => {

    await assertRejected(
        {
            path: `/v1/${API_KEY}/buildings_nl/../trees_nl/tileset.json`,
            config: {
                allowed_datasets: ["buildings_nl"]
            }
        },
        403,
        "Dataset not allowed"
    );

});

test("DATA cannot access unpublished sibling version", async () => {

    const { response, calls } = await request({
        path: `/v1/${API_KEY}/buildings_nl/../buildings_nl/tileset.json`,
        config: {
            allowed_datasets: ["buildings_nl"]
        }
    });

    assert.equal(response.status, 200);

    assert.deepEqual(calls.get, [
        "buildings_nl/current/tileset.json"
    ]);

});

test("DATA encoded parent segments cannot bypass dataset permissions", async () => {

    await assertRejected(
        {
            path: `/v1/${API_KEY}/buildings_nl/%2e%2e/trees_nl/tileset.json`,
            config: {
                allowed_datasets: ["buildings_nl"]
            }
        },
        403,
        "Dataset not allowed"
    );

});

//--------------------------------------------------
// Invalid expiration types
//--------------------------------------------------

const invalidExpirations = [
    "",
    4102444800000,
    true,
    false,
    [],
    {}
];

for (const [index, expiration] of invalidExpirations.entries()) {

    test(`Invalid expiration value ${index + 1} returns 403`, async () => {

        await assertRejected(
            {
                config: {
                    expires_at: expiration
                }
            },
            403,
            "API key expired"
        );

    });

}

//--------------------------------------------------
// Expiration also applies to HEAD and OPTIONS
//--------------------------------------------------

for (const method of ["HEAD", "OPTIONS"]) {

    test(`Expired API key rejects ${method}`, async () => {

        await assertRejected(
            {
                method,
                config: {
                    expires_at: "2000-01-01T00:00:00Z"
                }
            },
            403,
            "API key expired"
        );

    });

}
