import crypto from 'node:crypto';
import { expect, type APIRequestContext, type Page } from '@playwright/test';

const PROTOCOL_VERSION = '2025-06-18';
export const CALLBACK_ORIGIN = 'http://127.0.0.1:19876';
export const CALLBACK_URI = `${CALLBACK_ORIGIN}/callback`;

export interface OAuthRegistration {
  clientId: string;
  resource: string;
  authorizationEndpoint: string;
  tokenEndpoint: string;
}

export async function discoverAndRegisterClient(
  request: APIRequestContext,
  clientName: string,
): Promise<OAuthRegistration> {
  // 1. Discover protected resource and authorization server metadata via 401 challenge.
  const challenge = await request.post('/wp-json/mcp/mcp-adapter-default-server', {
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
    data: { jsonrpc: '2.0', id: 1, method: 'initialize', params: {} },
  });
  expect(challenge.status()).toBe(401);

  const wwwAuth = challenge.headers()['www-authenticate'] ?? '';
  const metaMatch = wwwAuth.match(/resource_metadata="([^"]+)"/);
  expect(metaMatch, `Expected resource_metadata in WWW-Authenticate: ${wwwAuth}`).not.toBeNull();
  expect(wwwAuth).toMatch(/scope="[^"]*\bmcp\b[^"]*"/);

  const protectedRes = await request.get(metaMatch![1]);
  expect(protectedRes.status()).toBe(200);
  const protectedDoc = (await protectedRes.json()) as {
    resource: string;
    authorization_servers: string[];
  };
  expect(protectedDoc.resource).toContain('/mcp/');

  const asUrl = `${protectedDoc.authorization_servers[0].replace(/\/$/, '')}/.well-known/oauth-authorization-server`;
  const asRes = await request.get(asUrl);
  expect(asRes.status()).toBe(200);
  const asDoc = (await asRes.json()) as {
    authorization_endpoint: string;
    token_endpoint: string;
    registration_endpoint: string;
    code_challenge_methods_supported: string[];
  };
  expect(asDoc.code_challenge_methods_supported).toContain('S256');

  // 2. Dynamic Client Registration (RFC 7591).
  const regRes = await request.post(asDoc.registration_endpoint, {
    data: { client_name: clientName, redirect_uris: [CALLBACK_URI] },
  });
  expect(regRes.status()).toBe(201);
  const client = (await regRes.json()) as { client_id: string };

  return {
    clientId: client.client_id,
    resource: protectedDoc.resource,
    authorizationEndpoint: asDoc.authorization_endpoint,
    tokenEndpoint: asDoc.token_endpoint,
  };
}

export function buildAuthorizeUrl(
  reg: OAuthRegistration,
  opts: { state: string; codeChallenge: string },
): string {
  const authUrl = new URL(reg.authorizationEndpoint);
  authUrl.searchParams.set('response_type', 'code');
  authUrl.searchParams.set('client_id', reg.clientId);
  authUrl.searchParams.set('redirect_uri', CALLBACK_URI);
  authUrl.searchParams.set('state', opts.state);
  authUrl.searchParams.set('scope', 'mcp offline_access');
  authUrl.searchParams.set('resource', reg.resource);
  authUrl.searchParams.set('code_challenge', opts.codeChallenge);
  authUrl.searchParams.set('code_challenge_method', 'S256');

  return authUrl.toString();
}

export interface OAuthSession {
  accessToken: string;
  refreshToken: string;
  clientId: string;
  resource: string;
  tokenEndpoint: string;
}

export function parseMcpBody(contentType: string, text: string): Record<string, unknown> {
  if (contentType.includes('text/event-stream')) {
    const dataLine = text
      .split('\n')
      .map((l) => l.trim())
      .find((l) => l.startsWith('data:'));
    if (dataLine) {
      return JSON.parse(dataLine.slice(5).trim()) as Record<string, unknown>;
    }
  }
  return JSON.parse(text) as Record<string, unknown>;
}

export function extractToolPayload(rpcResponse: Record<string, unknown>): Record<string, unknown> {
  const result = (rpcResponse.result ?? {}) as Record<string, unknown>;
  let raw: Record<string, unknown> = result;
  if (result.structuredContent && typeof result.structuredContent === 'object') {
    raw = result.structuredContent as Record<string, unknown>;
  } else {
    const content = Array.isArray(result.content) ? result.content : [];
    const first = content[0] as { text?: string } | undefined;
    if (first?.text) {
      try {
        raw = JSON.parse(first.text) as Record<string, unknown>;
      } catch {
        raw = { text: first.text };
      }
    }
  }
  // Unwrap mcp-adapter-execute-ability's { success, data } envelope when present.
  if (raw.success === true && raw.data && typeof raw.data === 'object' && !Array.isArray(raw.data)) {
    return raw.data as Record<string, unknown>;
  }
  return raw;
}

export async function authorizeViaBrowser(
  page: Page,
  request: APIRequestContext,
  clientName: string,
): Promise<OAuthSession> {
  const reg = await discoverAndRegisterClient(request, clientName);

  // 3. Browser authorization + wp-login + consent screen with PKCE S256.
  const verifier = crypto.randomBytes(32).toString('base64url');
  const codeChallenge = crypto.createHash('sha256').update(verifier).digest('base64url');
  const state = `state-${crypto.randomBytes(8).toString('hex')}`;

  await page.route(`${CALLBACK_ORIGIN}/**`, (route) =>
    route.fulfill({ status: 200, contentType: 'text/plain', body: 'callback captured' }),
  );

  await page.goto(buildAuthorizeUrl(reg, { state, codeChallenge }));

  if (page.url().includes('wp-login.php')) {
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'password');
    await page.click('#wp-submit');
    await page.waitForURL((url) => url.pathname.includes('/mcp-oauth/authorize'));
  }

  await expect(page.getByText('Authorize MCP access')).toBeVisible();
  await expect(page.getByText(clientName)).toBeVisible();
  await expect(page.getByText(CALLBACK_URI)).toBeVisible();

  await page.locator('button[name="consent"][value="allow"]').click();
  await page.waitForURL((url) => url.origin === CALLBACK_ORIGIN);

  const returned = new URL(page.url());
  expect(returned.searchParams.get('state')).toBe(state);
  const code = returned.searchParams.get('code');
  expect(code).toBeTruthy();

  // 4. Token exchange.
  const tokenRes = await request.post(reg.tokenEndpoint, {
    form: {
      grant_type: 'authorization_code',
      code: code!,
      code_verifier: verifier,
      client_id: reg.clientId,
      redirect_uri: CALLBACK_URI,
      resource: reg.resource,
    },
  });
  expect(tokenRes.status()).toBe(200);
  const tokens = (await tokenRes.json()) as {
    access_token: string;
    refresh_token: string;
    token_type: string;
  };
  expect(tokens.token_type).toBe('Bearer');

  return {
    accessToken: tokens.access_token,
    refreshToken: tokens.refresh_token,
    clientId: reg.clientId,
    resource: reg.resource,
    tokenEndpoint: reg.tokenEndpoint,
  };
}

export async function openMcpSession(
  request: APIRequestContext,
  resource: string,
  accessToken: string,
) {
  const initRes = await request.post(resource, {
    headers: {
      Authorization: `Bearer ${accessToken}`,
      'Content-Type': 'application/json',
      Accept: 'application/json, text/event-stream',
    },
    data: {
      jsonrpc: '2.0',
      id: 1,
      method: 'initialize',
      params: {
        protocolVersion: PROTOCOL_VERSION,
        capabilities: {},
        clientInfo: { name: 'gds-mcp-e2e', version: '1.0' },
      },
    },
  });
  expect(initRes.status(), await initRes.text()).toBe(200);
  const sessionId = initRes.headers()['mcp-session-id'];
  expect(sessionId).toBeTruthy();

  let nextId = 2;
  return {
    async rpc(method: string, params?: Record<string, unknown>) {
      const body: Record<string, unknown> = { jsonrpc: '2.0', id: nextId++, method };
      if (params) {
        body.params = params;
      }
      const res = await request.post(resource, {
        headers: {
          Authorization: `Bearer ${accessToken}`,
          'Content-Type': 'application/json',
          Accept: 'application/json, text/event-stream',
          'Mcp-Session-Id': sessionId!,
          'MCP-Protocol-Version': PROTOCOL_VERSION,
        },
        data: body,
      });
      const text = await res.text();
      return {
        status: res.status(),
        json: parseMcpBody(res.headers()['content-type'] ?? '', text),
      };
    },
    async discoverAbilities() {
      const res = await this.rpc('tools/call', {
        name: 'mcp-adapter-discover-abilities',
        arguments: {},
      });
      const payload = extractToolPayload(res.json);
      return ((payload.abilities as Array<{ name: string }>) ?? []).map((a) => a.name);
    },
    async callAbility(abilityName: string, parameters: Record<string, unknown> = {}) {
      return this.rpc('tools/call', {
        name: 'mcp-adapter-execute-ability',
        arguments: { ability_name: abilityName, parameters },
      });
    },
  };
}
