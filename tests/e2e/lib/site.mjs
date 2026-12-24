// What the tests know about the disposable site: the accounts seed.php and
// run.sh create, and helpers for TOTP, PKCE and OAuth.
import { createHash, createHmac, randomBytes } from 'node:crypto';

export const ADMIN = { username: 'admin', password: 'e2e-Admin-Password-1' };

// Must match E2E_TOTP_KEY in docker/fixtures/seed.php.
export const TOTP_KEY = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

export const MCP_PATH = '/api/index.php/v1/mcp';

/** RFC 6238 code (SHA-1, 6 digits, 30 s), `offset` steps from now. */
export function totp(key = TOTP_KEY, offset = 0) {
	const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	let bits = '';
	for (const c of key.replace(/=+$/, '').toUpperCase()) {
		bits += alphabet.indexOf(c).toString(2).padStart(5, '0');
	}
	const secret = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
	const counter = Buffer.alloc(8);
	counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000) + offset));
	const mac = createHmac('sha1', secret).update(counter).digest();
	const at = mac[mac.length - 1] & 0x0f;
	const n = (mac.readUInt32BE(at) & 0x7fffffff) % 1_000_000;
	return String(n).padStart(6, '0');
}

export function pkce() {
	const verifier = randomBytes(32).toString('base64url');
	const challenge = createHash('sha256').update(verifier).digest('base64url');
	return { verifier, challenge };
}

/** The loopback redirect the test client registers. Nothing listens there:
 *  the tests catch the browser's navigation to it. */
export const REDIRECT_URI = 'http://127.0.0.1:47123/callback';

/** Discovery, as an MCP client does it. */
export async function metadata(request) {
	const res = await request.get('/.well-known/oauth-authorization-server');
	if (res.status() !== 200) throw new Error(`authorization server metadata: HTTP ${res.status()}`);
	return res.json();
}

/** Dynamic client registration (RFC 7591), public client. */
export async function registerClient(request, meta, name = 'E2E test client') {
	const res = await request.post(meta.registration_endpoint, {
		data: {
			client_name: name,
			redirect_uris: [REDIRECT_URI],
			grant_types: ['authorization_code', 'refresh_token'],
			token_endpoint_auth_method: 'none',
		},
	});
	if (res.status() !== 201 && res.status() !== 200) {
		throw new Error(`register: HTTP ${res.status()} ${await res.text()}`);
	}
	return res.json();
}

export function authorizeUrl(meta, clientId, challenge, state, baseURL) {
	const u = new URL(meta.authorization_endpoint);
	u.searchParams.set('response_type', 'code');
	u.searchParams.set('client_id', clientId);
	u.searchParams.set('redirect_uri', REDIRECT_URI);
	u.searchParams.set('code_challenge', challenge);
	u.searchParams.set('code_challenge_method', 'S256');
	u.searchParams.set('state', state);
	u.searchParams.set('scope', 'mcp');
	u.searchParams.set('resource', new URL(MCP_PATH, baseURL).href);
	return u.href;
}

/** Catch the browser's redirect back to the client. Await this before the
 *  first navigation; `caught` then resolves to the redirect's URL.
 *  page.route() can't do this: it only sees the first URL of a redirect
 *  chain, so we watch for the request itself (nothing answers there; the
 *  browser's connection error afterwards doesn't matter). */
export async function catchRedirect(page) {
	const origin = new URL(REDIRECT_URI).origin;
	const caught = page
		.waitForRequest((r) => r.url().startsWith(origin), { timeout: 30_000 })
		.then((r) => new URL(r.url()));
	return { caught };
}

export async function exchangeCode(request, meta, clientId, code, verifier, baseURL) {
	return request.post(meta.token_endpoint, {
		form: {
			grant_type: 'authorization_code',
			code,
			redirect_uri: REDIRECT_URI,
			client_id: clientId,
			code_verifier: verifier,
			resource: new URL(MCP_PATH, baseURL).href,
		},
	});
}

export async function mcpCall(request, token, method, params = {}, id = 1) {
	return request.post(MCP_PATH, {
		headers: {
			Authorization: `Bearer ${token}`,
			Accept: 'application/json, text/event-stream',
		},
		data: { jsonrpc: '2.0', id, method, params },
	});
}
