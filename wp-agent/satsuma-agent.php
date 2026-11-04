<?php
/**
 * Plugin Name: Satsuma Agent
 * Description: Connects this site to Satsuma for inventory scans, update tracking and monitoring.
 * Version: 0.9.2
 * Requires PHP: 7.4
 * Author: Satsuma
 * Text Domain: satsuma-agent
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SATSUMA_AGENT_OPTION', 'satsuma_agent_token');

/**
 * Resolve the active token: the SATSUMA_AGENT_TOKEN constant wins over the stored option.
 */
function satsuma_agent_token(): string
{
    if (defined('SATSUMA_AGENT_TOKEN') && is_string(SATSUMA_AGENT_TOKEN) && SATSUMA_AGENT_TOKEN !== '') {
        return SATSUMA_AGENT_TOKEN;
    }

    $stored = get_option(SATSUMA_AGENT_OPTION, '');

    // Upgrade path: the plugin was previously named "shoal-agent" and
    // stored its token under a different option key — carry it over.
    if ($stored === '' && get_option('shoal_agent_token', '') !== '') {
        $stored = (string) get_option('shoal_agent_token');
        update_option(SATSUMA_AGENT_OPTION, $stored);
    }

    return is_string($stored) ? $stored : '';
}

/**
 * The running plugin version, parsed from our own header.
 */
function satsuma_agent_version(): string
{
    $data = get_file_data(__FILE__, ['Version' => 'Version']);

    return is_string($data['Version'] ?? null) ? $data['Version'] : '0.0.0';
}

/**
 * Remember which Satsuma instance manages this site. Sent as the
 * X-Satsuma-Url header on authorized requests; used for self-update checks.
 */
function satsuma_agent_capture_home(WP_REST_Request $request): void
{
    $home = (string) $request->get_header('X-Satsuma-Url');

    if ($home !== '' && filter_var($home, FILTER_VALIDATE_URL)) {
        $home = untrailingslashit($home);
        if (get_option('satsuma_agent_home') !== $home) {
            update_option('satsuma_agent_home', $home, false);
            // Home changed — the cached latest-version probe is stale.
            delete_transient('satsuma_agent_latest_version');
        }
    }
}

/**
 * Shared token check for all agent REST routes.
 */
function satsuma_agent_authorize(WP_REST_Request $request): bool
{
    $provided = (string) $request->get_header('X-Agent-Token');
    $expected = satsuma_agent_token();
    satsuma_agent_capture_home($request);

    return $provided !== ''
        && $expected !== ''
        && hash_equals($expected, $provided);
}

/**
 * HMAC-signed request check for write endpoints.
 *
 * X-Agent-Signature = HMAC_SHA256(token, "timestamp\nMETHOD\nroute\nnonce\nbody_sha256")
 * The token itself never travels. Signatures die after five minutes and every
 * nonce is single-use, so a captured request cannot be replayed.
 *
 * X-Agent-Action-Id + X-Agent-Action-Token additionally bind the request to
 * one specific authorized action (token = HMAC_SHA256(token, action_id));
 * each action id may be used only once.
 */
function satsuma_agent_verify_signature(WP_REST_Request $request): bool
{
    $secret = satsuma_agent_token();
    $timestamp = (string) $request->get_header('X-Agent-Timestamp');
    $nonce = (string) $request->get_header('X-Agent-Nonce');
    $signature = (string) $request->get_header('X-Agent-Signature');
    $action_id = (string) $request->get_header('X-Agent-Action-Id');
    $action_token = (string) $request->get_header('X-Agent-Action-Token');
    satsuma_agent_capture_home($request);

    if ($secret === '' || $signature === '' || $nonce === '' || $action_id === '') {
        return false;
    }

    if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
        return false;
    }

    $route = '/'.ltrim($request->get_route(), '/');
    $body_hash = hash('sha256', (string) $request->get_body());
    $expected = hash_hmac(
        'sha256',
        $timestamp."\n".$request->get_method()."\n".$route."\n".$nonce."\n".$body_hash,
        $secret,
    );

    if (!hash_equals($expected, $signature)) {
        return false;
    }

    $expected_action = hash_hmac('sha256', $action_id, $secret);

    if (!hash_equals($expected_action, $action_token)) {
        return false;
    }

    foreach (['nonce' => $nonce, 'action' => $action_id] as $kind => $value) {
        $key = 'satsuma_agent_used_'.md5($kind.$value);
        if (get_transient($key) !== false) {
            return false;
        }
        set_transient($key, 1, 600);
    }

    return true;
}

/**
 * Normalize a value that may be an object (stdClass from transients or
 * premium updaters) into an array.
 */
function satsuma_agent_to_array(mixed $value): array
{
    if (is_object($value)) {
        return (array) $value;
    }

    return is_array($value) ? $value : [];
}

add_action(
    'rest_api_init',
    function () {
        register_rest_route('agent/v1', '/ping', [
            'methods' => 'GET',
            'permission_callback' => 'satsuma_agent_authorize',
            'callback' => static function (): WP_REST_Response {
                return rest_ensure_response([
                    'ok' => true,
                    'wp_version' => get_bloginfo('version'),
                    'php_version' => PHP_VERSION,
                ]);
            },
        ]);

        register_rest_route('agent/v1', '/system-info', [
            'methods' => 'GET',
            'permission_callback' => 'satsuma_agent_authorize',
            'callback' => static function (): WP_REST_Response {
                require_once ABSPATH.'wp-admin/includes/plugin.php';
                require_once ABSPATH.'wp-admin/includes/update.php';

                // Premium updaters (e.g. WP Migrate) throttle their own remote
                // checks and skip injecting on every transient rebuild, so a
                // forced check would drop their entries. Snapshot the existing
                // response entries, force the fresh check, then restore any
                // entries the fresh check lost.
                $previousPluginResponses = satsuma_agent_to_array(
                    satsuma_agent_to_array(get_site_transient('update_plugins'))['response'] ?? []
                );
                $previousThemeResponses = satsuma_agent_to_array(
                    satsuma_agent_to_array(get_site_transient('update_themes'))['response'] ?? []
                );

                wp_version_check();
                wp_update_plugins();
                wp_update_themes();

                $updatePlugins = satsuma_agent_to_array(get_site_transient('update_plugins'));
                $updateThemes = satsuma_agent_to_array(get_site_transient('update_themes'));

                $pluginResponses = satsuma_agent_to_array($updatePlugins['response'] ?? []);
                $themeResponses = satsuma_agent_to_array($updateThemes['response'] ?? []);

                foreach ($previousPluginResponses as $file => $entry) {
                    if (!isset($pluginResponses[$file]) && !isset($updatePlugins['no_update'][$file])) {
                        $pluginResponses[$file] = $entry;
                    }
                }

                foreach ($previousThemeResponses as $stylesheet => $entry) {
                    if (!isset($themeResponses[$stylesheet]) && !isset($updateThemes['no_update'][$stylesheet])) {
                        $themeResponses[$stylesheet] = $entry;
                    }
                }

                $coreUpdate = null;
                foreach (satsuma_agent_to_array(get_core_updates(['dismissed' => false])) as $coreOffer) {
                    $coreOffer = satsuma_agent_to_array($coreOffer);

                    if (($coreOffer['response'] ?? '') === 'upgrade') {
                        $coreUpdate = $coreOffer;
                        break;
                    }
                }

                $plugins = [];
                foreach (get_plugins() as $file => $data) {
                    $pluginUpdate = satsuma_agent_to_array($pluginResponses[$file] ?? null);
                    $newVersion = $pluginUpdate['new_version'] ?? null;

                    $plugins[] = [
                        'name' => $data['Name'],
                        'slug' => dirname($file) === '.' ? sanitize_key($data['Name']) : dirname($file),
                        'version' => $data['Version'],
                        'is_active' => is_plugin_active($file),
                        'update_available' => $newVersion !== null
                            && version_compare((string) $data['Version'], (string) $newVersion, '<'),
                        'new_version' => $newVersion,
                    ];
                }

                $themes = [];
                foreach (wp_get_themes() as $theme) {
                    $stylesheet = $theme->get_stylesheet();
                    $themeUpdate = satsuma_agent_to_array($themeResponses[$stylesheet] ?? null);
                    $newVersion = $themeUpdate['new_version'] ?? null;

                    $themes[] = [
                        'name' => $theme->get('Name'),
                        'slug' => $stylesheet,
                        'version' => $theme->get('Version'),
                        'is_active' => $stylesheet === get_stylesheet(),
                        'update_available' => $newVersion !== null
                            && version_compare((string) $theme->get('Version'), (string) $newVersion, '<'),
                        'new_version' => $newVersion,
                    ];
                }

                return rest_ensure_response([
                    'wp_version' => get_bloginfo('version'),
                    'php_version' => PHP_VERSION,
                    'wp_latest_version' => $coreUpdate['version'] ?? null,
                    'core_update_available' => $coreUpdate !== null,
                    'plugins' => $plugins,
                    'themes' => $themes,
                ]);
            },
        ]);

        register_rest_route('agent/v1', '/update', [
            'methods' => 'POST',
            'permission_callback' => 'satsuma_agent_verify_signature',
            'args' => [
                'type' => ['required' => true, 'enum' => ['plugin', 'theme', 'core']],
                'slug' => ['required' => false, 'type' => 'string'],
            ],
            'callback' => 'satsuma_agent_run_update',
        ]);

        register_rest_route('agent/v1', '/backup', [
            'methods' => 'POST',
            'permission_callback' => 'satsuma_agent_verify_signature',
            'callback' => static function (): WP_REST_Response {
                $backup_id = wp_generate_uuid4();
                $backups = get_option('satsuma_agent_backups', []);
                $backups[$backup_id] = ['status' => 'pending', 'created_at' => time()];
                update_option('satsuma_agent_backups', $backups, false);
                wp_schedule_single_event(time(), 'satsuma_agent_run_backup', [$backup_id]);
                if (function_exists('spawn_cron')) {
                    spawn_cron();
                }

                return rest_ensure_response(['backup_id' => $backup_id]);
            },
        ]);

        register_rest_route('agent/v1', '/backup/(?P<id>[a-f0-9-]+)', [
            'methods' => 'GET',
            'permission_callback' => 'satsuma_agent_verify_signature',
            'callback' => static function (WP_REST_Request $request): WP_REST_Response {
                $backups = get_option('satsuma_agent_backups', []);
                $backup = $backups[$request->get_param('id')] ?? null;
                if ($backup === null) {
                    return new WP_REST_Response(['error' => 'unknown backup'], 404);
                }
                unset($backup['file'], $backup['token']);

                return rest_ensure_response($backup);
            },
        ]);

        register_rest_route('agent/v1', '/backup/(?P<id>[a-f0-9-]+)/download', [
            'methods' => 'GET',
            'permission_callback' => static function (WP_REST_Request $request): bool {
                $secret = satsuma_agent_token();
                $token = (string) $request->get_param('token');
                $expected = hash_hmac('sha256', 'backup-download:'.$request->get_param('id'), $secret);
                if ($secret === '' || !hash_equals($expected, $token)) {
                    return false;
                }
                // One-time use: reject if this backup was already downloaded.
                return get_transient('satsuma_agent_dl_'.md5($request->get_param('id'))) === false;
            },
            'callback' => static function (WP_REST_Request $request): void {
                $backups = get_option('satsuma_agent_backups', []);
                $backup = $backups[$request->get_param('id')] ?? null;
                $file = $backup['file'] ?? null;
                if ($file === null || !is_readable($file)) {
                    status_header(404);
                    exit;
                }
                set_transient('satsuma_agent_dl_'.md5($request->get_param('id')), 1, 86400);
                header('Content-Type: application/zip');
                header('Content-Length: '.filesize($file));
                header('Content-Disposition: attachment; filename="satsuma-backup-'.$request->get_param('id').'.zip"');
                readfile($file);
                exit;
            },
        ]);
    }
);

/**
 * Signed /update handler — runs the appropriate WP upgrader with a silent skin.
 */
function satsuma_agent_run_update(WP_REST_Request $request): WP_REST_Response
{
    require_once ABSPATH.'wp-admin/includes/file.php';
    require_once ABSPATH.'wp-admin/includes/update.php';
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
    require_once ABSPATH.'wp-admin/includes/theme.php';

    if (!WP_Filesystem()) {
        return new WP_REST_Response(['success' => false, 'error' => 'filesystem'], 200);
    }

    $type = $request->get_param('type');
    $slug = (string) $request->get_param('slug');
    $skin = new Automatic_Upgrader_Skin();

    if ($type === 'plugin') {
        $file = null;
        foreach (get_plugins() as $candidate => $data) {
            $pluginSlug = dirname($candidate) === '.' ? sanitize_key($data['Name']) : dirname($candidate);
            if ($pluginSlug === $slug) {
                $file = $candidate;
                break;
            }
        }
        if ($file === null) {
            return rest_ensure_response(['success' => false, 'error' => 'plugin not found']);
        }
        $old = get_plugins()[$file]['Version'] ?? null;
        $result = (new Plugin_Upgrader($skin))->upgrade($file);
        $new = get_plugins()[$file]['Version'] ?? null;
    } elseif ($type === 'theme') {
        if (wp_get_theme($slug)->exists() === false) {
            return rest_ensure_response(['success' => false, 'error' => 'theme not found']);
        }
        $old = wp_get_theme($slug)->get('Version');
        $result = (new Theme_Upgrader($skin))->upgrade($slug);
        $new = wp_get_theme($slug)->get('Version');
    } else {
        $updates = get_core_updates(['dismissed' => false]);
        $offer = null;
        foreach (satsuma_agent_to_array($updates) as $candidate) {
            $candidate = satsuma_agent_to_array($candidate);
            if (($candidate['response'] ?? '') === 'upgrade') {
                $offer = (object) $candidate;
                break;
            }
        }
        if ($offer === null) {
            return rest_ensure_response(['success' => false, 'error' => 'no core update available']);
        }
        $old = get_bloginfo('version');
        $result = (new Core_Upgrader($skin))->upgrade($offer);
        $new = $offer->version ?? null;
    }

    $errorMessages = is_wp_error($result)
        ? $result->get_error_messages()
        : array_values(array_filter((array) $skin->get_upgrade_messages(), 'is_string'));
    $error = $result === true ? null : (end($errorMessages) ?: 'upgrade failed');

    return rest_ensure_response([
        'success' => $result === true,
        'old_version' => $old,
        'new_version' => $new,
        'error' => $error,
    ]);
}

/**
 * WP-Cron handler: dumps the DB and zips the full WP install minus
 * uploads/ — enough to roll back core, plugin, or theme updates.
 */
add_action('satsuma_agent_run_backup', static function (string $backup_id): void {
    $backups = get_option('satsuma_agent_backups', []);
    if (!isset($backups[$backup_id])) {
        return;
    }
    $backups[$backup_id]['status'] = 'running';
    update_option('satsuma_agent_backups', $backups, false);

    try {
        $upload = wp_upload_dir();
        $dir = $upload['basedir'].'/satsuma-backups';
        wp_mkdir_p($dir);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new RuntimeException("Backup directory is not writable: {$dir}");
        }
        if (!file_exists($dir.'/.htaccess')) {
            file_put_contents($dir.'/.htaccess', "Require all denied\nDeny from all\n");
        }

        $sqlPath = $dir.'/db-'.$backup_id.'.sql';
        $sql = fopen($sqlPath, 'w');
        global $wpdb;
        foreach ($wpdb->get_col('SHOW TABLES') as $table) {
            $create = $wpdb->get_row('SHOW CREATE TABLE `'.$table.'`', ARRAY_N);
            fwrite($sql, "DROP TABLE IF EXISTS `$table`;\n".$create[1].";\n\n");
            $rows = $wpdb->get_results('SELECT * FROM `'.$table.'`', ARRAY_N);
            foreach ($rows as $row) {
                $values = implode(',', array_map(static fn ($v) => $v === null ? 'NULL' : "'".esc_sql($v)."'", $row));
                fwrite($sql, "INSERT INTO `$table` VALUES ($values);\n");
            }
            fwrite($sql, "\n");
        }
        fclose($sql);

        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP zip extension is not available on this site.');
        }

        $zipPath = $dir.'/backup-'.$backup_id.'.zip';
        $zip = new ZipArchive();
        $open = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($open !== true) {
            throw new RuntimeException("Could not create the backup zip (ZipArchive error {$open}).");
        }
        $zip->addFile($sqlPath, 'database.sql');
        $uploadsBase = realpath($upload['basedir']);
        $backupBase = realpath($dir);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $path = realpath($file->getPathname()) ?: $file->getPathname();
            if (($uploadsBase && strpos($path, $uploadsBase) === 0)
                || ($backupBase && strpos($path, $backupBase) === 0)) {
                continue;
            }
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen(ABSPATH)));
        }
        $zip->close();
        unlink($sqlPath);

        if (!is_file($zipPath) || filesize($zipPath) === 0) {
            throw new RuntimeException('The backup zip was not written (disk space or permissions).');
        }

        $backups[$backup_id] = array_merge($backups[$backup_id], [
            'status' => 'done',
            'file' => $zipPath,
            'size' => filesize($zipPath),
            'sha256' => hash_file('sha256', $zipPath),
        ]);
    } catch (Throwable $e) {
        $backups[$backup_id]['status'] = 'failed';
        $backups[$backup_id]['error'] = $e->getMessage();
    }
    update_option('satsuma_agent_backups', $backups, false);
});

add_action(
    'admin_menu',
    function () {
        add_options_page(
            __('Satsuma Agent', 'satsuma-agent'),
            __('Satsuma Agent', 'satsuma-agent'),
            'manage_options',
            'satsuma-agent',
            'satsuma_agent_render_settings_page'
        );
    }
);

add_action(
    'admin_init',
    function () {
        register_setting(
            'satsuma_agent',
            SATSUMA_AGENT_OPTION,
            [
                'type' => 'string',
                'sanitize_callback' => static function ($value): string {
                    return is_scalar($value) ? trim((string) $value) : '';
                },
                'default' => '',
            ]
        );
    }
);

function satsuma_agent_render_settings_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'satsuma-agent'));
    }

    $constantDefined = defined('SATSUMA_AGENT_TOKEN') && is_string(SATSUMA_AGENT_TOKEN) && SATSUMA_AGENT_TOKEN !== '';
    $token = satsuma_agent_token();
    $assets = plugins_url('assets/', __FILE__);
    $connected = $token !== '';
    ?>
    <div class="wrap satsuma-agent-wrap" style="max-width:1180px;">
        <h1 style="display:flex;align-items:center;gap:10px;">
            <img src="<?php echo esc_url($assets.'icon.svg'); ?>"
                 alt=""
                 style="width:28px;height:28px;display:block;border-radius:6px;" />
            <?php esc_html_e('Satsuma Agent', 'satsuma-agent'); ?>
        </h1>

        <div>
            <div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:24px;max-width:640px;">
                <h2 style="margin-top:0;"><?php esc_html_e('Connect this site to Satsuma', 'satsuma-agent'); ?></h2>
                <p><?php esc_html_e('Paste the API token generated for this site in your Satsuma dashboard (site page → Agent Setup).', 'satsuma-agent'); ?></p>

                <?php if ($connected) : ?>
                    <p>
                        <span style="display:inline-flex;align-items:center;gap:6px;background:#edf9f0;color:#1a7f37;border:1px solid #b8e6c4;border-radius:999px;padding:4px 12px;font-size:13px;">
                            <span style="width:8px;height:8px;border-radius:50%;background:#1a7f37;display:inline-block;"></span>
                            <?php esc_html_e('Token configured', 'satsuma-agent'); ?>
                        </span>
                    </p>
                <?php endif; ?>

                <?php if ($constantDefined) : ?>
                    <div class="notice notice-warning inline">
                        <p><?php esc_html_e('The SATSUMA_AGENT_TOKEN constant is defined, so it overrides the token stored below.', 'satsuma-agent'); ?></p>
                    </div>
                <?php endif; ?>

                <form action="options.php" method="post">
                    <?php settings_fields('satsuma_agent'); ?>
                    <table class="form-table" role="presentation" style="margin-top:0;">
                        <tr>
                            <th scope="row" style="padding-left:0;">
                                <label for="satsuma_agent_token"><?php esc_html_e('API token', 'satsuma-agent'); ?></label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="satsuma_agent_token"
                                    name="<?php echo esc_attr(SATSUMA_AGENT_OPTION); ?>"
                                    value="<?php echo esc_attr($token); ?>"
                                    class="regular-text code"
                                    autocomplete="off"
                                    spellcheck="false"
                                />
                                <p class="description">
                                    <?php
                                    if ($connected) {
                                        $masked = str_repeat('•', max(4, strlen($token) - 4)).substr($token, -4);
                                        echo esc_html(sprintf(
                                            /* translators: %s: masked token preview */
                                            __('Token is set (%s). The endpoint is authenticated with it.', 'satsuma-agent'),
                                            $masked
                                        ));
                                    } else {
                                        esc_html_e('No token stored yet — scans from Satsuma will be rejected until one is set.', 'satsuma-agent');
                                    }
                                    ?>
                                </p>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button(__('Save token', 'satsuma-agent')); ?>
                </form>

                <h3 style="margin-bottom:4px;"><?php esc_html_e('Agent endpoint', 'satsuma-agent'); ?></h3>
                <p><code><?php echo esc_url(rest_url('agent/v1/system-info')); ?></code></p>
            </div>

        </div>
    </div>
    <?php
}

/**
 * Self-update: when the connected Satsuma instance ships a newer agent,
 * inject it into WordPress's update transient so wp-admin and Satsuma's
 * own /update endpoint can upgrade this plugin. The home URL is learned
 * from the X-Satsuma-Url header on authorized requests — no config needed.
 * The latest-version probe is cached for 12 hours.
 */
add_filter('pre_set_site_transient_update_plugins', static function ($transient) {
    $home = (string) get_option('satsuma_agent_home', '');

    if ($home === '') {
        return $transient;
    }

    $latest = get_transient('satsuma_agent_latest_version');

    if ($latest === false) {
        $response = wp_remote_get($home.'/agent/latest', ['timeout' => 5]);
        $latest = is_wp_error($response)
            ? ''
            : (string) (json_decode(wp_remote_retrieve_body($response), true)['version'] ?? '');
        set_transient('satsuma_agent_latest_version', $latest, 12 * HOUR_IN_SECONDS);
    }

    if ($latest === '' || !version_compare($latest, satsuma_agent_version(), '>')) {
        return $transient;
    }

    $file = plugin_basename(__FILE__);
    $transient->response[$file] = (object) [
        'slug' => 'satsuma-agent',
        'plugin' => $file,
        'new_version' => $latest,
        'package' => $home.'/agent/download',
        'url' => $home,
    ];

    return $transient;
});

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('satsuma token', static function ($args): void {
        if (empty($args[0])) {
            WP_CLI::error('Usage: wp satsuma token <token>');
        }
        update_option(SATSUMA_AGENT_OPTION, (string) $args[0]);
        WP_CLI::success('Token stored.');
    });
}
