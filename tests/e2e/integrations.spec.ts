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

  const formRes = await mcp.callAbility('gds/forms-create', {
    title: `E2E Contact Form ${Date.now()}`,
    fields: [{ id: 1, type: 'text', label: 'Your Name' }],
  });
  expect(formRes.status).toBe(200);
  const form = extractToolPayload(formRes.json);
  const formId = Number(form.id);
  expect(formId).toBeGreaterThan(0);

  const feedRes = await mcp.callAbility('gds/feeds-create', {
    form_id: formId,
    addon_slug: 'gravityformswebhooks',
    meta: {
      feedName: 'E2E Webhook',
      requestURL: 'https://93.184.216.34/hook?api_key=supersecret123&mode=live',
      requestMethod: 'POST',
      requestHeaders: [{ key: 'Authorization', value: 'Bearer e2e-top-secret' }],
    },
  });
  expect(feedRes.status).toBe(200);
  const createdFeed = extractToolPayload(feedRes.json);
  const feedId = Number(createdFeed.id);
  expect(feedId).toBeGreaterThan(0);

  const readRes = await mcp.callAbility('gds/feeds-read', { id: feedId });
  expect(readRes.status).toBe(200);
  const readText = JSON.stringify(readRes.json);
  expect(readText).not.toContain('supersecret123');
  expect(readText).not.toContain('e2e-top-secret');
  expect(readText).toContain('********');

  const delRes = await mcp.callAbility('gds/feeds-delete', { id: feedId });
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

  const langsRes = await mcp.callAbility('gds/languages-list');
  expect(langsRes.status).toBe(200);
  expect(JSON.stringify(langsRes.json)).toContain('"fi"');

  const enPostRes = await mcp.callAbility('gds/content-create', {
    type: 'posts',
    title: `E2E English ${Date.now()}`,
    content: '<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->',
    status: 'publish',
    lang: 'en',
  });
  expect(enPostRes.status).toBe(200);
  const enPost = extractToolPayload(enPostRes.json);
  expect(typeof enPost.id).toBe('number');

  const fiPostRes = await mcp.callAbility('gds/translations-create', {
    source_id: enPost.id,
    lang: 'fi',
    title: `E2E Finnish ${Date.now()}`,
    status: 'publish',
  });
  expect(fiPostRes.status).toBe(200);
  const fiPost = extractToolPayload(fiPostRes.json);
  expect(typeof fiPost.id).toBe('number');

  const auditRes = await mcp.callAbility('gds/translations-audit', { post_type: 'post' });
  expect(auditRes.status).toBe(200);
  const audit = extractToolPayload(auditRes.json);
  const summary = (audit.summary ?? {}) as { fully_translated?: number };
  expect(Number(summary.fully_translated ?? 0)).toBeGreaterThanOrEqual(1);
});

test('ACF fields resource discovery and field write/read succeed through live MCP', async ({
  page,
  request,
}) => {
  const acfPro = hasPlugin('advanced-custom-fields-pro');
  const acfActive = acfPro || hasPlugin('advanced-custom-fields');
  if (!acfActive) {
    if (expectCommercial) {
      throw new Error('Expected ACF Pro to be active in commercial-plugin CI run.');
    }
    test.skip(true, 'ACF is not active.');
  }

  const oauth = await authorizeViaBrowser(page, request, 'ACF E2E Client');
  const mcp = await openMcpSession(request, oauth.resource, oauth.accessToken);

  const listRes = await mcp.rpc('resources/list');
  expect(listRes.status).toBe(200);
  const resources =
    (listRes.json.result as { resources?: Array<{ uri: string }> })?.resources ?? [];
  expect(resources.map((r) => r.uri)).toContain('acf://fields');

  const readRes = await mcp.rpc('resources/read', { uri: 'acf://fields' });
  expect(readRes.status).toBe(200);
  const contents =
    (readRes.json.result as { contents?: Array<{ text?: string }> })?.contents ?? [];
  expect(contents.length).toBeGreaterThan(0);
  const parsed = JSON.parse(contents[0].text ?? '{}') as {
    field_groups?: Array<{ key: string }>;
  };
  expect(Array.isArray(parsed.field_groups)).toBe(true);
  expect((parsed.field_groups ?? []).map((g) => g.key)).toContain('group_e2e_post_fields');

  // Create a post and round-trip ACF fields (including Pro repeater when ACF Pro is active).
  const created = await mcp.callAbility('gds/content-create', {
    type: 'posts',
    title: `E2E ACF Post ${Date.now()}`,
    status: 'publish',
  });
  expect(created.status).toBe(200);
  const postId = Number(extractToolPayload(created.json).id);
  expect(postId).toBeGreaterThan(0);

  const fields: Record<string, unknown> = { e2e_subtitle: 'Live MCP Subtitle' };
  if (acfPro) {
    fields.e2e_notes = [{ text: 'First repeater note' }, { text: 'Second repeater note' }];
  }
  const updated = await mcp.callAbility('gds/content-update', {
    type: 'posts',
    id: postId,
    fields,
  });
  expect(updated.status).toBe(200);

  const readBack = await mcp.callAbility('gds/content-read', { type: 'posts', id: postId });
  expect(readBack.status).toBe(200);
  const acf = (extractToolPayload(readBack.json).acf ?? {}) as Record<string, unknown>;
  expect(acf.e2e_subtitle).toBe('Live MCP Subtitle');
  if (acfPro) {
    expect(acf.e2e_notes).toEqual([
      { text: 'First repeater note' },
      { text: 'Second repeater note' },
    ]);
  }
});

test('Yoast SEO, Redirects (live HTTP 301), and Stream activity log work end-to-end through live MCP', async ({
  page,
  request,
}) => {
  const oauth = await authorizeViaBrowser(page, request, 'Integrations E2E Client');
  const mcp = await openMcpSession(request, oauth.resource, oauth.accessToken);

  const title = `E2E Integrations Post ${Date.now()}`;
  const created = await mcp.callAbility('gds/content-create', {
    type: 'posts',
    title,
    status: 'publish',
  });
  expect(created.status).toBe(200);
  const postId = Number(extractToolPayload(created.json).id);
  expect(postId).toBeGreaterThan(0);

  // 1. Yoast SEO update & read round-trip.
  if (hasPlugin('wordpress-seo')) {
    const seoUpdate = await mcp.callAbility('gds/seo-update', {
      object_type: 'post',
      id: postId,
      fields: {
        title: 'E2E SEO Title',
        description: 'E2E meta description',
        robots_index: 'noindex',
      },
    });
    expect(seoUpdate.status).toBe(200);

    const seoRead = await mcp.callAbility('gds/seo-read', { object_type: 'post', id: postId });
    expect(seoRead.status).toBe(200);
    const seoFields = (extractToolPayload(seoRead.json).fields ?? {}) as Record<string, unknown>;
    expect(seoFields.title).toBe('E2E SEO Title');
    expect(seoFields.description).toBe('E2E meta description');
    expect(seoFields.robots_index).toBe('noindex');
  }

  // 2. Redirects manage create + verify real HTTP 301 redirect in WordPress.
  if (hasPlugin('safe-redirect-manager') || hasPlugin('redirection')) {
    const fromPath = `/e2e-old-${Date.now()}`;
    const redirCreate = await mcp.callAbility('gds/redirects-manage', {
      action: 'create',
      from: fromPath,
      to: '/e2e-destination',
      status_code: 301,
    });
    expect(redirCreate.status).toBe(200);

    const httpRes = await request.get(fromPath, { maxRedirects: 0 });
    expect(httpRes.status()).toBe(301);
    expect(httpRes.headers().location ?? '').toContain('/e2e-destination');
  }

  // 3. Stream activity log returns the created post event.
  if (hasPlugin('stream')) {
    const streamRes = await mcp.callAbility('gds/activity-query', {
      connector: 'posts',
      search: title,
      per_page: 10,
    });
    expect(streamRes.status).toBe(200);
    const streamData = extractToolPayload(streamRes.json);
    expect(Number(streamData.total ?? 0)).toBeGreaterThanOrEqual(1);
    expect(JSON.stringify(streamData.entries)).toContain(title);
  }
});
