<?php
/**
 * Plugin Name: UA Short Links
 * Update URI: https://github.com/portallcomua/ua-short-links
 * Description: Короткі посилання сайту, особисті кабінети, статистика та рекламні кампанії.
 * Version: 2.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * License: GPL-2.0-or-later
 * Text Domain: ua-short-links
 */
if (!defined('ABSPATH')) exit;

define('UASL_VERSION', '2.0.0');
define('UASL_FILE', __FILE__);
define('UASL_SLUG', 'ua-short-links');

final class UA_Short_Links {
    private $links;
    private $ads;
    private $clicks;
    private $reserved = array('wp-admin','wp-login.php','wp-json','wp-content','wp-includes','wp-cron.php','xmlrpc.php','feed','comments','category','tag','author','page','search','shotlink');

    public function __construct() {
        global $wpdb;
        $this->links = $wpdb->prefix . 'uasl_links';
        $this->ads = $wpdb->prefix . 'uasl_advertisers';
        $this->clicks = $wpdb->prefix . 'uasl_clicks';
        add_action('init', array($this, 'maybe_upgrade'), 1);
        add_action('init', array($this, 'routes'));
        add_filter('query_vars', array($this, 'query_vars'));
        add_action('template_redirect', array($this, 'route'));
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_post_uasl_admin_create', array($this, 'admin_create'));
        add_action('admin_post_uasl_admin_delete', array($this, 'admin_delete'));
        add_action('admin_post_uasl_user_create', array($this, 'user_create'));
        add_action('admin_post_nopriv_uasl_register', array($this, 'register_user'));
        add_action('admin_post_uasl_user_delete', array($this, 'user_delete'));
        add_action('admin_post_uasl_ad_save', array($this, 'save_advertiser'));
        add_action('admin_post_uasl_ad_delete', array($this, 'delete_advertiser'));
        add_action('admin_post_uasl_settings_save', array($this, 'save_settings'));
        add_shortcode('ua_short_links', array($this, 'account_shortcode'));
        add_action('wp_enqueue_scripts', array($this, 'styles'));
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $links = $wpdb->prefix . 'uasl_links';
        $ads = $wpdb->prefix . 'uasl_advertisers';
        $clicks = $wpdb->prefix . 'uasl_clicks';
        dbDelta("CREATE TABLE $links (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            alias varchar(100) NOT NULL,
            target_url text NOT NULL,
            created_at datetime NOT NULL,
            clicks bigint(20) unsigned NOT NULL DEFAULT 0,
            owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            link_type varchar(20) NOT NULL DEFAULT 'admin',
            PRIMARY KEY  (id),
            UNIQUE KEY alias (alias),
            KEY owner_id (owner_id),
            KEY link_type (link_type)
        ) $charset;");
        dbDelta("CREATE TABLE $ads (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            advertiser_name varchar(190) NOT NULL,
            contact_name varchar(190) NOT NULL DEFAULT '',
            email varchar(190) NOT NULL DEFAULT '',
            phone varchar(80) NOT NULL DEFAULT '',
            ad_title varchar(255) NOT NULL DEFAULT '',
            ad_text text NOT NULL,
            landing_url text NOT NULL,
            starts_at datetime NOT NULL,
            ends_at datetime NOT NULL,
            amount decimal(12,2) NOT NULL DEFAULT 0,
            paid_at date DEFAULT NULL,
            payment_type varchar(30) NOT NULL DEFAULT 'cash',
            freemius_url text NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            impressions bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY dates (starts_at,ends_at)
        ) $charset;");
        dbDelta("CREATE TABLE $clicks (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            link_id bigint(20) unsigned NOT NULL,
            owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            clicked_at datetime NOT NULL,
            ip_hash char(64) NOT NULL DEFAULT '',
            user_agent varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY link_id (link_id),
            KEY owner_id (owner_id),
            KEY clicked_at (clicked_at)
        ) $charset;");
        if (!get_option('uasl_settings')) {
            add_option('uasl_settings', array('timer' => 5, 'page_title' => 'Короткі посилання'));
        }
        self::create_public_page();
        update_option('uasl_db_version', UASL_VERSION);
        flush_rewrite_rules();
    }

    private static function create_public_page() {
        $page = get_page_by_path('shotlink');
        if (!$page) {
            wp_insert_post(array(
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_title' => 'Короткі посилання',
                'post_name' => 'shotlink',
                'post_content' => '[ua_short_links]'
            ));
        } elseif ($page->post_type === 'page' && strpos((string)$page->post_content, '[ua_short_links]') === false) {
            wp_update_post(array('ID' => $page->ID, 'post_content' => rtrim((string)$page->post_content) . "\n\n[ua_short_links]"));
        }
    }

    public static function deactivate() { flush_rewrite_rules(); }

    public function maybe_upgrade() {
        if (get_option('uasl_db_version') !== UASL_VERSION) {
            self::activate();
        }
    }

    public function routes() {
        // Resolve only genuine WordPress 404s in template_redirect; existing pages, posts and REST routes stay untouched.
    }

    public function query_vars($vars) { return $vars; }

    private function settings() {
        return wp_parse_args(get_option('uasl_settings', array()), array('timer' => 5, 'page_title' => 'Короткі посилання'));
    }

    private function valid_url($url) {
        $url = esc_url_raw(trim((string)$url), array('http', 'https'));
        return $url && wp_http_validate_url($url) ? $url : '';
    }

    private function normalize_alias($alias) {
        $alias = strtolower(trim((string)$alias));
        $alias = trim($alias, "/ \t\n\r\0\x0B");
        return sanitize_title($alias);
    }

    private function alias_error($alias, $exclude_id = 0) {
        global $wpdb;
        if (!$alias || strlen($alias) > 100 || !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $alias)) return 'Використовуйте латинські літери, цифри, дефіс або підкреслення.';
        if (in_array($alias, $this->reserved, true)) return 'Ця адреса зарезервована WordPress або плагіном.';
        if (get_page_by_path($alias, OBJECT, array('page','post'))) return 'Така адреса вже використовується сторінкою або записом сайту.';
        $sql = "SELECT id FROM {$this->links} WHERE alias=%s";
        $args = array($alias);
        if ($exclude_id) { $sql .= ' AND id<>%d'; $args[] = absint($exclude_id); }
        if ($wpdb->get_var($wpdb->prepare($sql, $args))) return 'Таке коротке посилання вже існує.';
        return '';
    }

    private function create_link_record($url, $alias, $owner, $type) {
        global $wpdb;
        $url = $this->valid_url($url);
        $alias = $this->normalize_alias($alias);
        if (!$url) return new WP_Error('uasl_url', 'Вкажіть коректне посилання з http:// або https://.');
        $error = $this->alias_error($alias);
        if ($error) return new WP_Error('uasl_alias', $error);
        $ok = $wpdb->insert($this->links, array(
            'alias' => $alias, 'target_url' => $url, 'created_at' => current_time('mysql'),
            'owner_id' => absint($owner), 'link_type' => $type
        ), array('%s','%s','%s','%d','%s'));
        if (!$ok) return new WP_Error('uasl_db', 'Не вдалося зберегти посилання. Перевірте, чи не зайнятий цей код.');
        return (int)$wpdb->insert_id;
    }

    private function short_url($alias) { return home_url('/' . rawurlencode($alias) . '/'); }

    public function admin_menu() {
        add_menu_page('UA Short Links', 'Короткі посилання', 'manage_options', 'ua-short-links', array($this, 'admin_page'), 'dashicons-admin-links', 58);
        add_submenu_page('ua-short-links', 'Посилання', 'Посилання', 'manage_options', 'ua-short-links', array($this, 'admin_page'));
        add_submenu_page('ua-short-links', 'Рекламодавці', 'Рекламодавці', 'manage_options', 'ua-short-links-ads', array($this, 'ads_page'));
        add_submenu_page('ua-short-links', 'Монетизація', 'Монетизація', 'manage_options', 'ua-short-links-settings', array($this, 'settings_page'));
    }

    private function admin_header($title) {
        echo '<div class="wrap uasl-admin"><h1>' . esc_html($title) . '</h1>';
        if (!empty($_GET['uasl_notice'])) echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['uasl_notice']))) . '</p></div>';
    }

    public function admin_page() {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        $this->admin_header('Короткі посилання');
        echo '<div class="uasl-admin-grid"><section class="uasl-panel"><h2>Створити коротке посилання</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uasl_admin_create">'; wp_nonce_field('uasl_admin_create');
        echo '<p><label>Повне посилання</label><input class="regular-text" type="url" name="target_url" placeholder="https://example.com/page" required></p>';
        echo '<p><label>Короткий код</label><input class="regular-text" type="text" name="alias" placeholder="cpanel" required></p><p><button class="button button-primary">Створити</button></p></form></section>';
        echo '<section class="uasl-panel"><h2>Статистика</h2><p>Усього коротких посилань: <strong>' . (int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->links}") . '</strong></p><p>Усього переходів: <strong>' . (int)$wpdb->get_var("SELECT COALESCE(SUM(clicks),0) FROM {$this->links}") . '</strong></p></section></div>';
        $rows = $wpdb->get_results("SELECT * FROM {$this->links} WHERE link_type='admin' OR owner_id=0 ORDER BY id DESC LIMIT 500");
        echo '<h2>Створені посилання</h2><table class="widefat striped"><thead><tr><th>Коротке посилання</th><th>Куди веде</th><th>Переходи</th><th>Створено</th><th></th></tr></thead><tbody>';
        if ($rows) foreach ($rows as $row) {
            echo '<tr><td><a href="' . esc_url($this->short_url($row->alias)) . '" target="_blank" rel="noopener">' . esc_html($this->short_url($row->alias)) . '</a></td><td><a href="' . esc_url($row->target_url) . '" target="_blank" rel="noopener">' . esc_html(wp_trim_words($row->target_url, 10)) . '</a></td><td>' . (int)$row->clicks . '</td><td>' . esc_html($row->created_at) . '</td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Видалити посилання?\')"><input type="hidden" name="action" value="uasl_admin_delete"><input type="hidden" name="id" value="' . (int)$row->id . '">';
            wp_nonce_field('uasl_admin_delete_' . (int)$row->id); echo '<button class="button-link-delete">Видалити</button></form></td></tr>';
        }
        else echo '<tr><td colspan="5">Посилань поки немає.</td></tr>';
        echo '</tbody></table></div>';
    }

    public function admin_create() {
        if (!current_user_can('manage_options')) wp_die('Недостатньо прав.');
        check_admin_referer('uasl_admin_create');
        $result = $this->create_link_record(wp_unslash($_POST['target_url'] ?? ''), wp_unslash($_POST['alias'] ?? ''), 0, 'admin');
        $message = is_wp_error($result) ? $result->get_error_message() : 'Коротке посилання створено: ' . $this->short_url($this->get_alias($result));
        wp_safe_redirect(add_query_arg('uasl_notice', rawurlencode($message), admin_url('admin.php?page=ua-short-links'))); exit;
    }

    private function get_alias($id) {
        global $wpdb;
        return (string)$wpdb->get_var($wpdb->prepare("SELECT alias FROM {$this->links} WHERE id=%d", absint($id)));
    }

    public function admin_delete() {
        if (!current_user_can('manage_options')) wp_die('Недостатньо прав.');
        $id = absint($_POST['id'] ?? 0); check_admin_referer('uasl_admin_delete_' . $id);
        global $wpdb; $wpdb->delete($this->links, array('id' => $id), array('%d'));
        $wpdb->delete($this->clicks, array('link_id' => $id), array('%d'));
        wp_safe_redirect(admin_url('admin.php?page=ua-short-links&uasl_notice=' . rawurlencode('Посилання видалено.'))); exit;
    }

    public function account_shortcode() {
        if (!is_user_logged_in()) {
            $url = wp_login_url(home_url('/shotlink/'));
            ob_start();
            echo '<div class="uasl-box"><h2>Короткі посилання</h2>';
            if (!empty($_GET['uasl_msg'])) echo '<p class="uasl-message">' . esc_html(sanitize_text_field(wp_unslash($_GET['uasl_msg']))) . '</p>';
            echo '<p>Створення коротких посилань доступне після реєстрації та входу в кабінет.</p><p><a class="uasl-btn" href="' . esc_url($url) . '">Увійти</a></p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="uasl-form"><input type="hidden" name="action" value="uasl_register">';
            wp_nonce_field('uasl_register');
            echo '<h3>Створити обліковий запис</h3><label>Ім’я користувача</label><input name="username" autocomplete="username" required><label>Email</label><input type="email" name="email" autocomplete="email" required><label>Пароль</label><input type="password" name="password" autocomplete="new-password" minlength="10" required><button class="uasl-btn" type="submit">Зареєструватися</button></form></div>';
            return ob_get_clean();
        }
        global $wpdb;
        $user_id = get_current_user_id();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->links} WHERE owner_id=%d AND link_type='user' ORDER BY id DESC", $user_id));
        ob_start();
        echo '<div class="uasl-box"><h2>Мій кабінет коротких посилань</h2><p>Створюйте власні короткі адреси та переглядайте статистику переходів.</p>';
        if (!empty($_GET['uasl_msg'])) echo '<p class="uasl-message">' . esc_html(sanitize_text_field(wp_unslash($_GET['uasl_msg']))) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="uasl-form"><input type="hidden" name="action" value="uasl_user_create">';
        wp_nonce_field('uasl_user_create');
        echo '<label>Довге посилання</label><input type="url" name="target_url" placeholder="https://example.com/page" required>';
        echo '<label>Бажаний короткий код</label><input type="text" name="alias" placeholder="12345 або my-link" pattern="[A-Za-z0-9_-]{1,100}" required>';
        echo '<button class="uasl-btn" type="submit">Додати</button></form>';
        echo '<h3>Мої посилання</h3><div class="uasl-table-wrap"><table class="uasl-table"><thead><tr><th>Коротке посилання</th><th>Цільова адреса</th><th>Переходи</th><th>Дія</th></tr></thead><tbody>';
        if ($rows) foreach ($rows as $row) {
            echo '<tr><td><a href="' . esc_url($this->short_url($row->alias)) . '" target="_blank" rel="noopener">' . esc_html($this->short_url($row->alias)) . '</a></td><td>' . esc_html(wp_trim_words($row->target_url, 8)) . '</td><td>' . (int)$row->clicks . '</td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Видалити посилання?\')"><input type="hidden" name="action" value="uasl_user_delete"><input type="hidden" name="id" value="' . (int)$row->id . '">';
            wp_nonce_field('uasl_user_delete_' . (int)$row->id); echo '<button class="uasl-delete" type="submit">Видалити</button></form></td></tr>';
        }
        else echo '<tr><td colspan="4">Ви ще не створили жодного посилання.</td></tr>';
        echo '</tbody></table></div></div>';
        return ob_get_clean();
    }

    public function register_user() {
        check_admin_referer('uasl_register');
        $username = sanitize_user(wp_unslash($_POST['username'] ?? ''), true);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $password = (string) wp_unslash($_POST['password'] ?? '');
        if (!$username || !validate_username($username) || !is_email($email) || strlen($password) < 10 || username_exists($username) || email_exists($email)) {
            wp_safe_redirect(add_query_arg('uasl_msg', rawurlencode('Перевірте ім’я користувача, email і пароль (не менше 10 символів). Якщо акаунт уже існує — увійдіть.'), home_url('/shotlink/'))); exit;
        }
        $user_id = wp_insert_user(array('user_login'=>$username,'user_email'=>$email,'user_pass'=>$password,'role'=>'subscriber'));
        if (is_wp_error($user_id)) {
            wp_safe_redirect(add_query_arg('uasl_msg', rawurlencode($user_id->get_error_message()), home_url('/shotlink/'))); exit;
        }
        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id, true);
        wp_safe_redirect(home_url('/shotlink/')); exit;
    }

    public function user_create() {
        if (!is_user_logged_in()) wp_die('Потрібна авторизація.');
        check_admin_referer('uasl_user_create');
        $result = $this->create_link_record(wp_unslash($_POST['target_url'] ?? ''), wp_unslash($_POST['alias'] ?? ''), get_current_user_id(), 'user');
        $message = is_wp_error($result) ? $result->get_error_message() : 'Посилання створено: ' . $this->short_url($this->get_alias($result));
        wp_safe_redirect(add_query_arg('uasl_msg', rawurlencode($message), wp_get_referer() ?: home_url('/shotlink/'))); exit;
    }

    public function user_delete() {
        if (!is_user_logged_in()) wp_die('Потрібна авторизація.');
        $id = absint($_POST['id'] ?? 0); check_admin_referer('uasl_user_delete_' . $id);
        global $wpdb;
        $wpdb->delete($this->links, array('id' => $id, 'owner_id' => get_current_user_id(), 'link_type' => 'user'), array('%d','%d','%s'));
        $wpdb->delete($this->clicks, array('link_id' => $id, 'owner_id' => get_current_user_id()), array('%d','%d'));
        wp_safe_redirect(add_query_arg('uasl_msg', rawurlencode('Посилання видалено.'), wp_get_referer() ?: home_url('/shotlink/'))); exit;
    }

    public function ads_page() {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        $this->admin_header('Рекламодавці');
        echo '<section class="uasl-panel"><h2>Додати рекламодавця / рекламне розміщення</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uasl_ad_save">';
        wp_nonce_field('uasl_ad_save');
        echo '<div class="uasl-admin-grid"><p><label>Назва рекламодавця</label><input class="regular-text" name="advertiser_name" required></p><p><label>Контактна особа</label><input class="regular-text" name="contact_name"></p><p><label>Email</label><input class="regular-text" type="email" name="email"></p><p><label>Телефон</label><input class="regular-text" name="phone"></p><p><label>Заголовок реклами</label><input class="regular-text" name="ad_title"></p><p><label>Сторінка рекламодавця (URL переходу з реклами)</label><input class="regular-text" type="url" name="landing_url" required></p><p><label>Початок розміщення</label><input type="datetime-local" name="starts_at" required></p><p><label>Завершення розміщення</label><input type="datetime-local" name="ends_at" required></p><p><label>Сума, грн</label><input type="number" step="0.01" min="0" name="amount" value="0"></p><p><label>Дата оплати</label><input type="date" name="paid_at"></p><p><label>Тип оплати</label><select name="payment_type"><option value="cash">Готівка</option><option value="card">На карту</option><option value="freemius">Freemius</option></select></p><p><label>Посилання Freemius</label><input class="regular-text" type="url" name="freemius_url"></p><p><label>Статус</label><select name="status"><option value="active">Активний</option><option value="paused">Призупинений</option></select></p></div><p><label>Текст рекламного оголошення</label><textarea name="ad_text" rows="4" class="large-text"></textarea></p><p><button class="button button-primary">Зберегти рекламодавця</button></p></form></section>';
        $rows = $wpdb->get_results("SELECT * FROM {$this->ads} ORDER BY id DESC");
        echo '<h2>Розміщення</h2><table class="widefat striped"><thead><tr><th>Рекламодавець</th><th>Період</th><th>Сума</th><th>Оплата</th><th>Freemius</th><th>Покази</th><th>Статус</th><th></th></tr></thead><tbody>';
        if ($rows) foreach ($rows as $ad) {
            $types = array('cash'=>'Готівка','card'=>'На карту','freemius'=>'Freemius');
            echo '<tr><td><strong>' . esc_html($ad->advertiser_name) . '</strong><br>' . esc_html($ad->contact_name) . '<br>' . esc_html($ad->email) . '<br>' . esc_html($ad->phone) . '</td><td>' . esc_html($ad->starts_at) . '<br>— ' . esc_html($ad->ends_at) . '</td><td>' . esc_html(number_format((float)$ad->amount, 2, ',', ' ')) . ' грн</td><td>' . esc_html($types[$ad->payment_type] ?? $ad->payment_type) . '<br>' . esc_html($ad->paid_at ?: 'Не вказано') . '</td><td>';
            if ($ad->freemius_url) echo '<a href="' . esc_url($ad->freemius_url) . '" target="_blank" rel="noopener">Посилання оплати</a><br><button type="button" class="button uasl-copy" data-copy="' . esc_attr($ad->freemius_url) . '">Копіювати</button>';
            echo '</td><td>' . (int)$ad->impressions . '</td><td>' . esc_html($ad->status) . '</td><td><a class="button" href="' . esc_url(add_query_arg('edit_ad',(int)$ad->id,admin_url('admin.php?page=ua-short-links-ads'))) . '">Редагувати</a> <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Видалити рекламодавця?\')"><input type="hidden" name="action" value="uasl_ad_delete"><input type="hidden" name="id" value="' . (int)$ad->id . '">';
            wp_nonce_field('uasl_ad_delete_' . (int)$ad->id); echo '<button class="button-link-delete">Видалити</button></form></td></tr>';
        } else echo '<tr><td colspan="8">Рекламодавців поки немає.</td></tr>';
        echo '</tbody></table>';
        if (!empty($_GET['edit_ad'])) {
            $edit_ad = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->ads} WHERE id=%d", absint($_GET['edit_ad'])));
            if ($edit_ad) {
                echo '<section class="uasl-panel"><h2>Редагувати рекламодавця: ' . esc_html($edit_ad->advertiser_name) . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uasl_ad_save"><input type="hidden" name="id" value="' . (int)$edit_ad->id . '">';
                wp_nonce_field('uasl_ad_save');
                $fields = array(
                    'advertiser_name'=>array('Назва рекламодавця','text'), 'contact_name'=>array('Контактна особа','text'),
                    'email'=>array('Email','email'), 'phone'=>array('Телефон','text'), 'ad_title'=>array('Заголовок реклами','text'),
                    'landing_url'=>array('URL рекламодавця','url'), 'starts_at'=>array('Початок (дата й час)','datetime-local'),
                    'ends_at'=>array('Завершення (дата й час)','datetime-local'), 'amount'=>array('Сума, грн','number'),
                    'paid_at'=>array('Дата оплати','date'), 'freemius_url'=>array('Посилання Freemius','url')
                );
                echo '<div class="uasl-admin-grid">';
                foreach ($fields as $key=>$meta) {
                    $value = (string)$edit_ad->$key;
                    if ($meta[1] === 'datetime-local') $value = substr(str_replace(' ','T',$value),0,16);
                    echo '<p><label>' . esc_html($meta[0]) . '</label><input class="regular-text" type="' . esc_attr($meta[1]) . '" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '"' . ($key === 'amount' ? ' step="0.01" min="0"' : '') . (in_array($key,array('advertiser_name','landing_url','starts_at','ends_at'),true) ? ' required' : '') . '></p>';
                }
                echo '<p><label>Тип оплати</label><select name="payment_type"><option value="cash" ' . selected($edit_ad->payment_type,'cash',false) . '>Готівка</option><option value="card" ' . selected($edit_ad->payment_type,'card',false) . '>На карту</option><option value="freemius" ' . selected($edit_ad->payment_type,'freemius',false) . '>Freemius</option></select></p><p><label>Статус</label><select name="status"><option value="active" ' . selected($edit_ad->status,'active',false) . '>Активний</option><option value="paused" ' . selected($edit_ad->status,'paused',false) . '>Призупинений</option></select></p></div><p><label>Текст реклами</label><textarea class="large-text" rows="4" name="ad_text">' . esc_textarea($edit_ad->ad_text) . '</textarea></p><p><button class="button button-primary">Зберегти зміни</button> <a class="button" href="' . esc_url(admin_url('admin.php?page=ua-short-links-ads')) . '">Скасувати</a></p></form></section>';
            }
        }
        echo '<script>document.querySelectorAll(".uasl-copy").forEach(function(b){b.addEventListener("click",function(){navigator.clipboard.writeText(b.dataset.copy);b.textContent="Скопійовано";});});</script></div>';
    }

    public function save_advertiser() {
        if (!current_user_can('manage_options')) wp_die('Недостатньо прав.');
        check_admin_referer('uasl_ad_save');
        global $wpdb;
        $name = sanitize_text_field(wp_unslash($_POST['advertiser_name'] ?? ''));
        $landing = $this->valid_url(wp_unslash($_POST['landing_url'] ?? ''));
        $start = sanitize_text_field(wp_unslash($_POST['starts_at'] ?? ''));
        $end = sanitize_text_field(wp_unslash($_POST['ends_at'] ?? ''));
        if (!$name || !$landing || !$start || !$end || strtotime($end) <= strtotime($start)) {
            wp_safe_redirect(admin_url('admin.php?page=ua-short-links-ads&uasl_notice=' . rawurlencode('Перевірте назву, URL та період рекламного розміщення.'))); exit;
        }
        $type = sanitize_key($_POST['payment_type'] ?? 'cash');
        if (!in_array($type, array('cash','card','freemius'), true)) $type = 'cash';
        $status = sanitize_key($_POST['status'] ?? 'active');
        if (!in_array($status, array('active','paused'), true)) $status = 'paused';
        $data = array(
            'advertiser_name'=>$name, 'contact_name'=>sanitize_text_field(wp_unslash($_POST['contact_name'] ?? '')),
            'email'=>sanitize_email(wp_unslash($_POST['email'] ?? '')), 'phone'=>sanitize_text_field(wp_unslash($_POST['phone'] ?? '')),
            'ad_title'=>sanitize_text_field(wp_unslash($_POST['ad_title'] ?? '')), 'ad_text'=>sanitize_textarea_field(wp_unslash($_POST['ad_text'] ?? '')),
            'landing_url'=>$landing, 'starts_at'=>str_replace('T',' ',$start) . ':00', 'ends_at'=>str_replace('T',' ',$end) . ':00',
            'amount'=>max(0,(float)($_POST['amount'] ?? 0)), 'paid_at'=>sanitize_text_field(wp_unslash($_POST['paid_at'] ?? '')) ?: null,
            'payment_type'=>$type, 'freemius_url'=>$this->valid_url(wp_unslash($_POST['freemius_url'] ?? '')),
            'status'=>$status
        );
        $edit_id = absint($_POST['id'] ?? 0);
        if ($edit_id) $wpdb->update($this->ads, $data, array('id'=>$edit_id));
        else { $data['created_at'] = current_time('mysql'); $wpdb->insert($this->ads, $data); }
        wp_safe_redirect(admin_url('admin.php?page=ua-short-links-ads&uasl_notice=' . rawurlencode('Дані рекламодавця збережено.'))); exit;
    }

    public function delete_advertiser() {
        if (!current_user_can('manage_options')) wp_die('Недостатньо прав.');
        $id = absint($_POST['id'] ?? 0); check_admin_referer('uasl_ad_delete_' . $id);
        global $wpdb; $wpdb->delete($this->ads, array('id'=>$id), array('%d'));
        wp_safe_redirect(admin_url('admin.php?page=ua-short-links-ads&uasl_notice=' . rawurlencode('Рекламодавця видалено.'))); exit;
    }

    public function settings_page() {
        if (!current_user_can('manage_options')) return;
        $s = $this->settings();
        $this->admin_header('Монетизація та налаштування');
        echo '<section class="uasl-panel"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uasl_settings_save">';
        wp_nonce_field('uasl_settings_save');
        echo '<p><label>Тривалість рекламної сторінки (секунди)</label><input type="number" name="timer" min="0" max="120" value="' . (int)$s['timer'] . '"></p><p class="description">Після завершення таймера відвідувач автоматично переходить на початкову адресу. Значення 0 вимикає очікування.</p><p><label>Назва публічної сторінки</label><input class="regular-text" name="page_title" value="' . esc_attr($s['page_title']) . '"></p><p><button class="button button-primary">Зберегти налаштування</button></p></form></section>';
        echo '<section class="uasl-panel"><h2>Публічний сервіс</h2><p>Сторінка кабінету: <a href="' . esc_url(home_url('/shotlink/')) . '" target="_blank" rel="noopener">' . esc_html(home_url('/shotlink/')) . '</a></p><p>Шорткод: <code>[ua_short_links]</code></p><p>Користувачі створюють посилання безкоштовно. Перед переходом відображається активна реклама, якщо на цей момент є чинне рекламне розміщення.</p></section></div>';
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) wp_die('Недостатньо прав.');
        check_admin_referer('uasl_settings_save');
        $page_title = sanitize_text_field(wp_unslash($_POST['page_title'] ?? 'Короткі посилання'));
        update_option('uasl_settings', array(
            'timer'=>max(0,min(120,absint($_POST['timer'] ?? 5))),
            'page_title'=>$page_title
        ));
        $page = get_page_by_path('shotlink');
        if ($page && $page_title) wp_update_post(array('ID'=>$page->ID,'post_title'=>$page_title));
        wp_safe_redirect(admin_url('admin.php?page=ua-short-links-settings&uasl_notice=' . rawurlencode('Налаштування збережено.'))); exit;
    }

    public function route() {
        $alias = get_query_var('uasl_alias');
        if (!$alias && is_404()) {
            $request_path = trim((string) parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
            $home_path = trim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
            if ($home_path !== '' && strpos($request_path, $home_path . '/') === 0) $request_path = substr($request_path, strlen($home_path) + 1);
            if ($request_path !== '' && strpos($request_path, '/') === false && !in_array(strtolower($request_path), $this->reserved, true)) $alias = $request_path;
        }
        if (!$alias || is_admin()) return;
        global $wpdb;
        $alias = $this->normalize_alias($alias);
        $link = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->links} WHERE alias=%s", $alias));
        if (!$link) return;
        $this->record_click($link);
        $this->show_interstitial($link);
        exit;
    }

    private function record_click($link) {
        global $wpdb;
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : '';
        $wpdb->query($wpdb->prepare("UPDATE {$this->links} SET clicks=clicks+1 WHERE id=%d", (int)$link->id));
        $wpdb->insert($this->clicks, array(
            'link_id'=>(int)$link->id, 'owner_id'=>(int)$link->owner_id, 'clicked_at'=>current_time('mysql'),
            'ip_hash'=>$ip ? hash_hmac('sha256', $ip, wp_salt('auth')) : '', 'user_agent'=>$ua
        ), array('%d','%d','%s','%s','%s'));
    }

    private function show_interstitial($link) {
        global $wpdb;
        $now = current_time('mysql');
        $ad = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->ads} WHERE status='active' AND starts_at<=%s AND ends_at>=%s ORDER BY RAND() LIMIT 1",
            $now, $now
        ));
        $timer = (int)$this->settings()['timer'];
        $target = $this->valid_url($link->target_url);
        if (!$target) wp_die('Цільова адреса цього посилання некоректна.');
        if ($ad) $wpdb->query($wpdb->prepare("UPDATE {$this->ads} SET impressions=impressions+1 WHERE id=%d", (int)$ad->id));
        nocache_headers();
        status_header(200);
        echo '<!doctype html><html lang="uk"><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Реклама — ' . esc_html(get_bloginfo('name')) . '</title><style>
        *{box-sizing:border-box}body{margin:0;padding:20px;background:#f3f5f8;color:#202733;font:16px/1.5 Arial,sans-serif}.uasl-adbox{max-width:760px;margin:5vh auto;padding:32px;background:#fff;border:1px solid #e0e5ec;border-radius:16px;text-align:center;box-shadow:0 8px 35px #172b4d12}.uasl-adbox h1{font-size:26px;margin:0 0 18px}.uasl-adbox p{margin:12px 0}.uasl-adtitle{font-size:22px;font-weight:700}.uasl-timer{font-size:20px;font-weight:700;margin:25px 0}.uasl-go{display:inline-block;padding:13px 28px;background:#1769aa;color:#fff;text-decoration:none;border-radius:8px;font-weight:700}.uasl-note{font-size:13px;color:#738095}@media(max-width:600px){.uasl-adbox{padding:22px 16px;margin:2vh auto}}
        </style></head><body><main class="uasl-adbox"><h1>Підтримайте рекламодавців</h1>';
        if ($ad) {
            echo '<p class="uasl-adtitle">' . esc_html($ad->ad_title ?: $ad->advertiser_name) . '</p>';
            if ($ad->ad_text) echo '<p>' . nl2br(esc_html($ad->ad_text)) . '</p>';
            echo '<p><a class="uasl-go" href="' . esc_url($ad->landing_url) . '" target="_blank" rel="nofollow sponsored noopener">Сайт рекламодавця</a></p>';
        } else {
            echo '<p>Рекламне місце тимчасово вільне.</p>';
        }
        $continue = esc_url($target);
        if ($timer > 0) echo '<div class="uasl-timer">Перехід через <span id="uasl-count">' . $timer . '</span> сек.</div>';
        echo '<a class="uasl-go" id="uasl-continue" href="' . $continue . '">Продовжити до потрібної сторінки</a><p class="uasl-note">Ви перейдете за коротким посиланням після завершення очікування.</p></main>';
        if ($timer > 0) {
            echo '<script>(function(){var n=' . $timer . ',e=document.getElementById("uasl-count"),u=' . wp_json_encode($continue) . ';var t=setInterval(function(){n--;e.textContent=n;if(n<=0){clearInterval(t);window.location.href=u;}},1000);document.getElementById("uasl-continue").addEventListener("click",function(){clearInterval(t);});})();</script>';
        }
        echo '</body></html>';
    }

    public function styles() {
        wp_register_style('uasl-public', false, array(), UASL_VERSION);
        wp_enqueue_style('uasl-public');
        wp_add_inline_style('uasl-public', '.uasl-box{max-width:980px;margin:28px auto;padding:26px;background:#fff;border:1px solid #e2e6eb;border-radius:14px;box-shadow:0 4px 18px rgba(0,0,0,.05)}.uasl-box h2{text-align:center;margin-top:0}.uasl-form{max-width:650px;margin:20px auto;padding:20px;background:#f7f9fb;border-radius:10px}.uasl-form label{display:block;font-weight:600;margin:12px 0 5px}.uasl-form input{width:100%;padding:12px;border:1px solid #cbd2da;border-radius:7px}.uasl-btn{display:inline-block;border:0;border-radius:7px;padding:12px 22px;background:#1769aa;color:#fff!important;text-decoration:none;cursor:pointer}.uasl-delete{border:0;background:#b42318;color:#fff;padding:8px 12px;border-radius:6px;cursor:pointer}.uasl-table-wrap{overflow-x:auto}.uasl-table{width:100%;border-collapse:collapse}.uasl-table th,.uasl-table td{padding:11px;border-bottom:1px solid #e6e9ee;text-align:left;vertical-align:top}.uasl-message{padding:12px;background:#edf7ed;border-radius:7px}.uasl-admin .uasl-panel{background:#fff;border:1px solid #dcdcde;padding:18px;margin:18px 0;border-radius:8px}.uasl-admin-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px}.uasl-admin label{display:block;font-weight:600;margin-bottom:5px}.uasl-admin input,.uasl-admin select,.uasl-admin textarea{max-width:100%}.uasl-admin .regular-text{width:100%}');
    }
}

register_activation_hook(__FILE__, array('UA_Short_Links', 'activate'));
register_deactivation_hook(__FILE__, array('UA_Short_Links', 'deactivate'));
new UA_Short_Links();

require_once __DIR__ . '/ua-repo-updater.php';
new UA_Repo_Updater(__FILE__, 'portallcomua/ua-short-links', 'ua-short-links', UASL_VERSION, 'ua-short-links.zip', 'UA Short Links');
