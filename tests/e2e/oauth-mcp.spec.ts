import crypto from 'node:crypto';
import { expect, test } from '@playwright/test';
import {
  authorizeViaBrowser,
  buildAuthorizeUrl,
  CALLBACK_ORIGIN,
  CALLBACK_URI,
  discoverAndRegisterClient,
  extractToolPayload,
  openMcpSession,
} from './mcp';
import { createAppPassword, ensureSubscriberUser, wpEvalJson } from './wp';

test('full OAuth 2.1 browser consent, live MCP JSON-RPC, refresh rotation, and wp-admin revocation', async ({
  page,
  request,
}) => {
  const oauth = await authorizeViaBrowser(page, request, 'Playwright E2E Client');
  const mcp = await openMcpSession(request, oauth.resource, oauth.accessToken);

  // List MCP tools and discover public gds/* abilities through the adapter.
  const list = await mcp.rpc('tools/list');
  expect(list.status).toBe(200);
  const toolNames = ((list.json.result as { tools: Array<{ name: string }> }).tools ?? []).map(
    (t) => t.name,
  );
  expect(toolNames).toContain('mcp-adapter-discover-abilities');
  expect(toolNames).toContain('mcp-adapter-execute-ability');

  const abilityNames = await mcp.discoverAbilities();
  expect(abilityNames).toContain('gds/help');
  expect(abilityNames).toContain('gds/content-create');

  // Create a real post over MCP and verify _undo is stripped for remote clients.
  const title = `E2E MCP Post ${Date.now()}`;
  const created = await mcp.callAbility('gds/content-create', {
    type: 'posts',
    title,
    content: '<!-- wp:paragraph --><p>Created over live MCP</p><!-- /wp:paragraph -->',
    status: 'draft',
  });
  expect(created.status).toBe(200);
  const payload = extractToolPayload(created.json);
  expect(typeof payload.id).toBe('number');
  expect(payload).not.toHaveProperty('_undo');

  const storedTitle = wpEvalJson<string>(`return get_the_title(${Number(payload.id)});`);
  expect(storedTitle).toBe(title);

  // Remote clients must be blocked from gds/mail-send.
  const mail = await mcp.callAbility('gds/mail-send', {
    to: ['test@example.com'],
    subject: 'Blocked',
    body: 'Should not send remotely',
  });
  expect(JSON.stringify(mail.json)).toContain('only available in the gds-assistant chat');

  // Refresh token rotation: first use succeeds, new access token works.
  const rotated = await request.post(oauth.tokenEndpoint, {
    form: {
      grant_type: 'refresh_token',
      refresh_token: oauth.refreshToken,
      client_id: oauth.clientId,
    },
  });
  expect(rotated.status()).toBe(200);
  const rotatedTokens = (await rotated.json()) as { access_token: string; refresh_token: string };
  expect(rotatedTokens.access_token).not.toBe(oauth.accessToken);

  // Verify the connection shows up in wp-admin Users -> MCP connections and can be revoked.
  await page.goto('/wp-admin/users.php?page=gds-mcp-connections');
  const row = page.locator('tr', { hasText: oauth.clientId });
  await expect(row).toBeVisible();
  await row.getByRole('link', { name: 'Revoke' }).click();
  await expect(page.getByText('The connection was revoked')).toBeVisible();

  // Revoked token must now be rejected with 401.
  const afterRevoke = await request.post(oauth.resource, {
    headers: {
      Authorization: `Bearer ${rotatedTokens.access_token}`,
      'Content-Type': 'application/json',
      Accept: 'application/json, text/event-stream',
    },
    data: { jsonrpc: '2.0', id: 99, method: 'tools/list' },
  });
  expect(afterRevoke.status()).toBe(401);
});

test('direct /wp-abilities/v1 REST calls enforce RemoteClient protections', async ({ request }) => {
  // Anonymous visitors must be rejected.
  const anon = await request.get(
    '/wp-json/wp-abilities/v1/abilities/gds/blocks-get/run?input[name]=core/paragraph',
  );
  expect(anon.status()).toBe(401);

  // Even an authenticated admin via Application Password over /wp-abilities/v1
  // is treated as a remote client and cannot run gds/mail-send.
  const appPassword = createAppPassword(`e2e-${Date.now()}`);
  const basic = Buffer.from(`admin:${appPassword}`).toString('base64');

  const mailRes = await request.post('/wp-json/wp-abilities/v1/abilities/gds/mail-send/run', {
    headers: {
      Authorization: `Basic ${basic}`,
      'Content-Type': 'application/json',
    },
    data: {
      input: {
        to: ['test@example.com'],
        subject: 'REST mail test',
        body: 'Must be blocked over REST',
      },
    },
  });
  expect(mailRes.status()).toBe(403);
  expect(await mailRes.text()).toContain('not_available_remotely');
});

test('OAuth negative flows: deny consent, wrong PKCE verifier, and subscriber blocked', async ({
  page,
  request,
}) => {
  const reg = await discoverAndRegisterClient(request, 'Negative Flow Client');

  await page.route(`${CALLBACK_ORIGIN}/**`, (route) =>
    route.fulfill({ status: 200, contentType: 'text/plain', body: 'callback captured' }),
  );

  // 1. Clicking Cancel returns error=access_denied with the original state and no code.
  const verifier1 = crypto.randomBytes(32).toString('base64url');
  const challenge1 = crypto.createHash('sha256').update(verifier1).digest('base64url');
  const denyState = `deny-${crypto.randomBytes(6).toString('hex')}`;

  await page.goto(buildAuthorizeUrl(reg, { state: denyState, codeChallenge: challenge1 }));
  if (page.url().includes('wp-login.php')) {
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'password');
    await page.click('#wp-submit');
    await page.waitForURL((url) => url.pathname.includes('/mcp-oauth/authorize'));
  }

  await page.locator('button[name="consent"][value="deny"]').click();
  await page.waitForURL((url) => url.origin === CALLBACK_ORIGIN);
  const deniedUrl = new URL(page.url());
  expect(deniedUrl.searchParams.get('error')).toBe('access_denied');
  expect(deniedUrl.searchParams.get('state')).toBe(denyState);
  expect(deniedUrl.searchParams.get('code')).toBeNull();

  // 2. Exchanging a valid code with a mismatched PKCE code_verifier is rejected.
  const verifier2 = crypto.randomBytes(32).toString('base64url');
  const challenge2 = crypto.createHash('sha256').update(verifier2).digest('base64url');
  await page.goto(buildAuthorizeUrl(reg, { state: 'pkce-check', codeChallenge: challenge2 }));
  await page.locator('button[name="consent"][value="allow"]').click();
  await page.waitForURL((url) => url.origin === CALLBACK_ORIGIN);
  const code = new URL(page.url()).searchParams.get('code');
  expect(code).toBeTruthy();

  const badExchange = await request.post(reg.tokenEndpoint, {
    form: {
      grant_type: 'authorization_code',
      code: code!,
      code_verifier: 'wrong-verifier-that-does-not-match-challenge-at-all',
      client_id: reg.clientId,
      redirect_uri: CALLBACK_URI,
      resource: reg.resource,
    },
  });
  expect(badExchange.status()).toBe(400);
  const badJson = (await badExchange.json()) as { error?: string };
  expect(badJson.error).toBe('invalid_grant');

  // 3. A Subscriber without edit_posts is blocked from authorizing (HTTP 403).
  ensureSubscriberUser('e2e_subscriber', 'subpass123!');
  await page.context().clearCookies();
  await page.goto(buildAuthorizeUrl(reg, { state: 'sub-check', codeChallenge: challenge2 }));
  await page.fill('#user_login', 'e2e_subscriber');
  await page.fill('#user_pass', 'subpass123!');
  await page.click('#wp-submit');
  await page.waitForURL((url) => url.pathname.includes('/mcp-oauth/authorize'));

  await expect(page.getByText('not allowed to connect an MCP client')).toBeVisible();
  await expect(page.locator('button[name="consent"][value="allow"]')).toHaveCount(0);
});
