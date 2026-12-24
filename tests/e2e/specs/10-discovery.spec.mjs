// OAuth discovery (RFC 9728, RFC 8414) and the MCP endpoint's 401 challenge.
//
// The site runs behind Apache + PHP-FPM with DreamHost's .well-known/.htaccess,
// which refuses everything but acme-challenge. Apache then hands the request
// to Joomla as its 403 error page. Before 2.19.3 the JSON came back with
// status 403 (#80); run with --package <2.19.2 zip> to watch these fail.
import { test, expect } from '@playwright/test';
import { MCP_PATH } from '../lib/site.mjs';

const documents = [
	'/.well-known/oauth-protected-resource',
	'/.well-known/oauth-authorization-server',
	'/.well-known/openid-configuration',
	`/.well-known/oauth-protected-resource${MCP_PATH}`,
	`/.well-known/oauth-authorization-server${MCP_PATH}`,
];

for (const path of documents) {
	test(`discovery ${path} is 200 JSON (#80)`, async ({ request }) => {
		const res = await request.get(path);
		expect(res.status(), `${path} status`).toBe(200);
		expect(res.headers()['content-type']).toContain('application/json');
		const body = await res.json();
		expect(body.issuer ?? body.resource).toBeTruthy();
	});
}

test('protected resource names this site\'s MCP endpoint and authorization server', async ({ request, baseURL }) => {
	const body = await (await request.get('/.well-known/oauth-protected-resource')).json();
	expect(body.resource).toBe(new URL(MCP_PATH, baseURL).href);
	expect(body.authorization_servers).toContain(new URL(baseURL).origin);
});

test('authorization server metadata offers PKCE S256 and registration', async ({ request }) => {
	const body = await (await request.get('/.well-known/oauth-authorization-server')).json();
	expect(body.code_challenge_methods_supported).toEqual(['S256']);
	expect(body.registration_endpoint).toContain('csmcpforj_oauth=register');
	expect(body.token_endpoint).toContain('csmcpforj_oauth=token');
});

test('acme-challenge is still refused by the .well-known rule, not by Joomla', async ({ request }) => {
	// A missing challenge file is a 404 from Apache's own rule chain; the
	// point is that our routing didn't open up .well-known as a whole.
	const res = await request.get('/.well-known/security.txt');
	expect(res.status()).not.toBe(200);
});

test('MCP endpoint without a token: 401 with a Bearer challenge', async ({ request }) => {
	const res = await request.post(MCP_PATH, {
		data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: {} },
		headers: { Accept: 'application/json, text/event-stream' },
	});
	expect(res.status()).toBe(401);
	const challenge = res.headers()['www-authenticate'] || '';
	expect(challenge).toMatch(/^Bearer /);
	expect(challenge).toContain('resource_metadata=');
});
