import { expect, test } from '@playwright/test';
import { authorizeViaBrowser, extractToolPayload, openMcpSession } from './mcp';
import { ensurePolylangLanguages, hasPlugin } from './wp';

const expectCommercial = process.env.EXPECT_COMMERCIAL_PLUGINS === 'true';

test('Gravity Forms + Webhooks end-to-end through live MCP with secret masking', async ({
  page,
  request,
}) => {
  const gfActive = hasPlugin('gravityforms');
  if (!gfActive) {
    if (expectCommercial) {
      throw new Error('Expected Gravity Forms to be active in commercial-plugin CI run.');
    }
    test.skip(true, 'Gravity Forms is not active.');
  }

  const oauth = await authorizeViaBrowser(page, request, 'GF E2E Client');
  const mcp = await openMcpSession(request, oauth.resource, oauth.accessToken);

  const formRes = await mcp.callTool('gds/forms-create', {
    title: `E2E Contact Form ${Date.now()}`,
    fields: [{ id: 1, type: 'text', label: 'Your Name' }],
  });
  expect(formRes.status).toBe(200);
  const form = extractToolPayload(formRes.json);
  expect(typeof form.id).toBe('number');

  const feedRes = await mcp.callTool('gds/feeds-create', {
    form_id: form.id,
    addon_slug: 'gravityformswebhooks',
    meta: {
      feedName: 'E2E Webhook',
      requestURL: 'https://example.com/hook?api_key=supersecret123&mode=live',
      requestMethod: 'POST',
      requestHeaders: [{ key: 'Authorization', value: 'Bearer e2e-top-secret' }],
    },
  });
  expect(feedRes.status).toBe(200);
  const createdFeed = extractToolPayload(feedRes.json);
  expect(typeof createdFeed.id).toBe('number');

  const readRes = await mcp.callTool('gds/feeds-read', { id: createdFeed.id });
  expect(readRes.status).toBe(200);
  const readText = JSON.stringify(readRes.json);
  expect(readText).not.toContain('supersecret123');
  expect(readText).not.toContain('e2e-top-secret');
  expect(readText).toContain('********');

  const delRes = await mcp.callTool('gds/feeds-delete', { id: createdFeed.id });
  expect(delRes.status).toBe(200);
});

test('Polylang post translation and audit end-to-end through live MCP', async ({
  page,
  request,
}) => {
  const pllActive = hasPlugin('polylang-pro') || hasPlugin('polylang');
  if (!pllActive) {
    if (expectCommercial) {
      throw new Error('Expected Polylang Pro to be active in commercial-plugin CI run.');
    }
    test.skip(true, 'Polylang is not active.');
  }

  expect(ensurePolylangLanguages()).toBe(true);

  const oauth = await authorizeViaBrowser(page, request, 'Polylang E2E Client');
  const mcp = await openMcpSession(request, oauth.resource, oauth.accessToken);

  const langsRes = await mcp.callTool('gds/translations-list-languages');
  expect(langsRes.status).toBe(200);
  expect(JSON.stringify(langsRes.json)).toContain('"fi"');

  const enPostRes = await mcp.callTool('gds/content-create', {
    type: 'posts',
    title: `E2E English ${Date.now()}`,
    content: '<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->',
    status: 'publish',
    lang: 'en',
  });
  expect(enPostRes.status).toBe(200);
  const enPost = extractToolPayload(enPostRes.json);
  expect(typeof enPost.id).toBe('number');

  const fiPostRes = await mcp.callTool('gds/translations-create', {
    source_id: enPost.id,
    lang: 'fi',
    title: `E2E Finnish ${Date.now()}`,
    status: 'publish',
  });
  expect(fiPostRes.status).toBe(200);
  const fiPost = extractToolPayload(fiPostRes.json);
  expect(typeof fiPost.id).toBe('number');

  const auditRes = await mcp.callTool('gds/translations-audit', { post_type: 'post' });
  expect(auditRes.status).toBe(200);
  const audit = extractToolPayload(auditRes.json);
  expect(Number(audit.fully_translated ?? 0)).toBeGreaterThanOrEqual(1);
});

test('ACF fields discovery succeeds through live MCP', async ({ page, request }) => {
  const acfActive = hasPlugin('advanced-custom-fields-pro') || hasPlugin('advanced-custom-fields');
  if (!acfActive) {
    if (expectCommercial) {
      throw new Error('Expected ACF Pro to be active in commercial-plugin CI run.');
    }
    test.skip(true, 'ACF is not active.');
  }

  const oauth = await authorizeViaBrowser(page, request, 'ACF E2E Client');
  const mcp = await openMcpSession(request, oauth.resource, oauth.accessToken);

  const res = await mcp.callTool('gds/acf-fields');
  expect(res.status).toBe(200);
  const payload = extractToolPayload(res.json);
  expect(Array.isArray(payload.field_groups)).toBe(true);
});
