// The whole sign-in an AI app makes: registration, the browser's login and
// two-factor, consent, the token, and MCP calls with it. Then the ways it
// must refuse.
import { test, expect } from '@playwright/test';
import {
	authorizeUrl, catchRedirect, exchangeCode, mcpCall, metadata, pkce, registerClient,
} from '../lib/site.mjs';
import { fillSiteLogin, passTwoFactor } from '../lib/login.mjs';

/** Runs the browser part up to the consent page. Returns the page state. */
async function toConsent(page, request, baseURL, { wrongPasswordFirst = false } = {}) {
	const meta = await metadata(request);
	const client = await registerClient(request, meta);
	const { verifier, challenge } = pkce();
	const state = `s-${Date.now()}`;
	const { caught: redirected } = await catchRedirect(page);

	await page.goto(authorizeUrl(meta, client.client_id, challenge, state, baseURL));

	// #81: a login form must be on the page, with or without a login menu item.
	await expect(page.locator('input[name="password"]')).toBeVisible();

	// #82: from here on the address only names the waiting request.
	expect(page.url()).not.toContain('redirect_uri=');

	if (wrongPasswordFirst) {
		await fillSiteLogin(page, 'not-the-password');
		await expect(page.locator('input[name="password"]')).toBeVisible();
	}
	await fillSiteLogin(page);

	// Two-factor before consent: the consent page must not show before the code.
	await expect(page.locator('button[name="decision"]')).toHaveCount(0);
	expect(await passTwoFactor(page)).toBe(true);
	await expect(page.locator('button[name="decision"][value="allow"]')).toBeVisible();

	return { meta, client, verifier, state, redirected };
}

test('sign-in with two-factor, consent, token and MCP calls', async ({ page, request, baseURL }) => {
	const { meta, client, verifier, state, redirected } = await toConsent(page, request, baseURL);

	await page.locator('button[name="decision"][value="allow"]').click();
	const back = await redirected;
	expect(back.searchParams.get('state')).toBe(state);
	const code = back.searchParams.get('code');
	expect(code).toBeTruthy();

	const tokenRes = await exchangeCode(request, meta, client.client_id, code, verifier, baseURL);
	expect(tokenRes.status()).toBe(200);
	const token = await tokenRes.json();
	expect(token.token_type).toMatch(/bearer/i);
	expect(token.access_token).toBeTruthy();
	expect(token.refresh_token).toBeTruthy();

	const init = await mcpCall(request, token.access_token, 'initialize', {
		protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'e2e', version: '1' },
	});
	expect(init.status()).toBe(200);
	expect((await init.json()).result.serverInfo.name).toBeTruthy();

	const list = await mcpCall(request, token.access_token, 'tools/list', {}, 2);
	expect(list.status()).toBe(200);
	expect((await list.json()).result.tools.length).toBeGreaterThan(10);

	// Refresh works and gives a working access token.
	const refreshed = await request.post(meta.token_endpoint, {
		form: { grant_type: 'refresh_token', refresh_token: token.refresh_token, client_id: client.client_id },
	});
	expect(refreshed.status()).toBe(200);
	const fresh = await refreshed.json();
	expect((await mcpCall(request, fresh.access_token, 'tools/list', {}, 3)).status()).toBe(200);

	// A revoked token is refused.
	const revoked = await request.post(meta.revocation_endpoint, {
		form: { token: fresh.access_token, client_id: client.client_id },
	});
	expect(revoked.status()).toBe(200);
	expect((await mcpCall(request, fresh.access_token, 'tools/list', {}, 4)).status()).toBe(401);
});

test('a code used twice is refused and ends the tokens it gave (RFC 6749 4.1.2)', async ({ page, request, baseURL }) => {
	const { meta, client, verifier, redirected } = await toConsent(page, request, baseURL);
	await page.locator('button[name="decision"][value="allow"]').click();
	const code = (await redirected).searchParams.get('code');

	const first = await (await exchangeCode(request, meta, client.client_id, code, verifier, baseURL)).json();
	expect((await mcpCall(request, first.access_token, 'tools/list')).status()).toBe(200);

	const again = await exchangeCode(request, meta, client.client_id, code, verifier, baseURL);
	expect(again.status()).toBe(400);
	expect((await again.json()).error).toBe('invalid_grant');

	// The effect, not just the refusal: what the first exchange gave is gone.
	expect((await mcpCall(request, first.access_token, 'tools/list', {}, 2)).status()).toBe(401);
	const refresh = await request.post(meta.token_endpoint, {
		form: { grant_type: 'refresh_token', refresh_token: first.refresh_token, client_id: client.client_id },
	});
	expect(refresh.status()).toBe(400);
});

test('a wrong password first does not lose the waiting sign-in', async ({ page, request, baseURL }) => {
	const { redirected } = await toConsent(page, request, baseURL, { wrongPasswordFirst: true });
	await page.locator('button[name="decision"][value="allow"]').click();
	expect((await redirected).searchParams.get('code')).toBeTruthy();
});

test('Deny returns access_denied and no code', async ({ page, request, baseURL }) => {
	const { state, redirected } = await toConsent(page, request, baseURL);
	await page.locator('button[name="decision"][value="deny"]').click();
	const back = await redirected;
	expect(back.searchParams.get('error')).toBe('access_denied');
	expect(back.searchParams.get('code')).toBeNull();
	expect(back.searchParams.get('state')).toBe(state);
});

test('the token endpoint refuses a wrong PKCE verifier', async ({ page, request, baseURL }) => {
	const { meta, client, redirected } = await toConsent(page, request, baseURL);
	await page.locator('button[name="decision"][value="allow"]').click();
	const code = (await redirected).searchParams.get('code');

	const res = await exchangeCode(request, meta, client.client_id, code, pkce().verifier, baseURL);
	expect(res.status()).toBe(400);
	expect((await res.json()).error).toBe('invalid_grant');
});

test('registration refuses a plain-http redirect that is not loopback', async ({ request }) => {
	const meta = await metadata(request);
	const res = await request.post(meta.registration_endpoint, {
		data: { client_name: 'bad', redirect_uris: ['http://evil.example/cb'], token_endpoint_auth_method: 'none' },
	});
	expect(res.status()).toBe(400);
	expect((await res.json()).error).toBe('invalid_redirect_uri');
});
