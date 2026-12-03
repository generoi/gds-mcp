import { execFileSync } from 'node:child_process';

/**
 * Run a WP-CLI command against wp-env's development site and return stdout
 * stripped of wp-env's own status banner lines.
 */
export function wp(...args: string[]): string {
  const out = execFileSync('pnpm', ['exec', 'wp-env', 'run', 'cli', 'wp', ...args], {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  const lines = out
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '' && !line.startsWith('ℹ') && !line.startsWith('✔'));

  return lines[lines.length - 1] ?? '';
}

export function wpEvalJson<T>(php: string): T {
  const raw = wp('eval', `echo wp_json_encode((static function () { ${php} })());`);
  return JSON.parse(raw) as T;
}

export function hasPlugin(slug: string): boolean {
  return wpEvalJson<boolean>(`
    if (! function_exists('is_plugin_active')) {
      require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    foreach (get_option('active_plugins', []) as $file) {
      if (str_starts_with($file, ${JSON.stringify(slug + '/')})) {
        return true;
      }
    }
    return false;
  `);
}

export function ensurePolylangLanguages(): boolean {
  return wpEvalJson<boolean>(`
    if (! function_exists('PLL') || ! PLL() || ! isset(PLL()->model)) {
      return false;
    }
    $model = PLL()->model;
    $model->clean_languages_cache();
    $langs = [
      ['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'rtl' => 0, 'flag' => 'us', 'term_group' => 0],
      ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'rtl' => 0, 'flag' => 'fi', 'term_group' => 1],
    ];
    foreach ($langs as $lang) {
      if (! $model->get_language($lang['slug'])) {
        $model->add_language($lang);
      }
    }
    $model->update_default_lang('en');
    $model->clean_languages_cache();
    return true;
  `);
}

export function createAppPassword(label: string): string {
  return wp('user', 'application-password', 'create', '1', label, '--porcelain');
}
