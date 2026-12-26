<?php
/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Menu, page frame and shared helpers of the settings screens.
 */
final class Admin
{
    public const SETUP = 's-edv-mail';
    public const CONNECTIONS = 's-edv-mail-connections';
    public const LOG = 's-edv-mail-log';
    public const REPORTS = 's-edv-mail-reports';
    public const ALERTS = 's-edv-mail-alerts';
    public const OPTIONS = 's-edv-mail-options';

    /**
     * Messages for the screen that is being shown.
     */
    private static array $notices = [];

    private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M17.91 2.09 9.22 5.14 12.82 6.74zM17.91 2.09 13.3 7.18 14.86 10.78zM7.69 6.13 2.13 8.07 4.44 9.1zM7.69 6.13 4.74 9.38 5.74 11.69zM14.12 12.21 8.56 14.15 10.87 15.18zM14.12 12.21 11.17 15.46 12.17 17.77z"/></svg>';

    /**
     * Adds the menus, the settings link in the plugin list, the assets and the form handlers.
     */
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('network_admin_menu', static function (): void {
            add_submenu_page(
                'settings.php', 'Mail by Schönfelder EDV', 'S-EDV Mail', 'manage_network_options',
                self::SETUP, [OptionsPage::class, 'network']
            );
        });
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_filter('plugin_action_links_' . plugin_basename(PLUGIN_FILE), static function (array $links): array {
            if (!current_user_can(Settings::capability())) {
                return $links;
            }
            array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url(self::url(self::SETUP)), esc_html__('Settings', 's-edv-mail')));
            return $links;
        });
        Actions::register();
    }

    /**
     * The screens of the plugin by menu slug, each with its title and the function that renders it.
     */
    public static function pages(): array
    {
        return [
            self::SETUP => [__('Setup', 's-edv-mail'), [SetupPage::class, 'setup']],
            self::CONNECTIONS => [__('Connections', 's-edv-mail'), [SetupPage::class, 'connections']],
            self::LOG => [__('Email log', 's-edv-mail'), [LogPage::class, 'log']],
            self::REPORTS => [__('Reports', 's-edv-mail'), [LogPage::class, 'reports']],
            self::ALERTS => [__('Alerts', 's-edv-mail'), [OptionsPage::class, 'alerts']],
            self::OPTIONS => [__('Options', 's-edv-mail'), [OptionsPage::class, 'options']],
        ];
    }

    /**
     * Adds the menu with one entry for each screen.
     */
    public static function menu(): void
    {
        add_menu_page(
            'Mail by Schönfelder EDV', 'S-EDV Mail', Settings::capability(), self::SETUP, [self::class, 'render'],
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icons are passed as a data URI.
            'data:image/svg+xml;base64,' . base64_encode(self::MENU_ICON),
            81
        );
        foreach (self::pages() as $slug => [$title]) {
            add_submenu_page(self::SETUP, $title . ' · Mail by Schönfelder EDV', $title, Settings::capability(), $slug, [self::class, 'render']);
        }
    }

    /**
     * Slug of the plugin screen that is being shown, or an empty string on any other screen.
     */
    public static function current(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the screen to show.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        return isset(self::pages()[$page]) ? $page : '';
    }

    /**
     * Loads the stylesheet and the script, but only on the screens of this plugin.
     */
    public static function assets(): void
    {
        if (self::current() === '') {
            return;
        }
        wp_enqueue_style('s-edv-mail', plugins_url('assets/admin.css', PLUGIN_FILE), [], self::file_version('admin.css'));
        wp_enqueue_script('s-edv-mail', plugins_url('assets/admin.js', PLUGIN_FILE), [], self::file_version('admin.js'), true);
        $lost = [];
        foreach (self::current() === self::OPTIONS ? Settings::RETENTION : [] as $days) {
            $number = Queue::lost_with($days);
            if ($number > 0) {
                $lost[$days] = ['count' => $number, 'question' => Queue::lost_text($number) . ' ' . __('Shorten the storage time all the same?', 's-edv-mail')];
            }
        }
        wp_localize_script('s-edv-mail', 'sEdvMail', [
            'lost' => $lost,
            'presets' => SetupPage::presets(),
            'services' => Providers::all(),
            /* translators: %d: number of selected entries. */
            'confirmDelete' => __('Delete the selected entries with their archived content permanently? Selected: %d', 's-edv-mail'),
        ]);
    }

    /**
     * Version of a script or stylesheet for its address. The file time tells the browser about a new file, also when the
     * version of the plugin stays the same.
     */
    public static function file_version(string $file): string
    {
        return VERSION . '.' . (int) filemtime(plugin_dir_path(PLUGIN_FILE) . 'assets/' . $file);
    }

    /**
     * Address of a plugin screen. The arguments are encoded here and must be passed as they are.
     */
    public static function url(string $page, array $args = []): string
    {
        // add_query_arg() does not encode values, and a search may contain characters such as + or &.
        return add_query_arg(['page' => $page] + array_map(static fn($value): string => rawurlencode((string) $value), $args), admin_url('admin.php'));
    }

    /**
     * Ends the request with status 403 unless the user may manage the plugin.
     */
    public static function authorize(): void
    {
        if (!current_user_can(Settings::capability())) {
            wp_die(esc_html__('You are not allowed to manage Mail by Schönfelder EDV.', 's-edv-mail'), '', ['response' => 403]);
        }
    }

    /**
     * Shows the current user a notice on the next screen of the plugin, at the top or in the card named by $place.
     */
    public static function notice(string $type, string $message, array $help = [], string $place = ''): void
    {
        Flash::add(get_current_user_id(), $type, $message, $help, $place);
    }

    /**
     * Prints the notices for one place, an empty string stands for the top of the screen.
     */
    public static function notices(string $place): void
    {
        foreach (self::$notices as $flash) {
            if (($flash['place'] ?? '') !== $place) {
                continue;
            }
            // WordPress moves every notice without the class inline to the top of the screen.
            ?>
            <div class="notice notice-<?php echo esc_attr($flash['type']); ?> is-dismissible<?php echo empty($flash['help']) ? '' : ' s-edv-mail-help'; ?><?php echo $place === '' ? '' : ' inline'; ?>">
                <p><?php echo esc_html($flash['message']); ?></p>
                <?php self::help((array) ($flash['help'] ?? [])); ?>
            </div>
            <?php
        }
    }

    /**
     * Prints an explanation: what happened, the steps of the attempt, what to do now and the technical answer.
     */
    public static function help(array $help): void
    {
        if (($help['title'] ?? '') !== '') {
            echo '<p class="s-edv-mail-help-title"><strong>' . esc_html($help['title']) . '</strong></p>';
        }
        if (($help['text'] ?? '') !== '') {
            echo '<p>' . esc_html($help['text']) . '</p>';
        }
        $stages = Guidance::stages($help);
        if ($stages) {
            echo '<ol class="s-edv-mail-trail">';
            foreach ($stages as $stage) {
                echo '<li class="is-' . esc_attr($stage['state']) . '">' . esc_html($stage['label'])
                    . ' <span class="screen-reader-text">(' . esc_html($stage['text']) . ')</span></li>';
            }
            echo '</ol>';
        }
        if (!empty($help['steps'])) {
            echo '<p class="s-edv-mail-help-lead">' . esc_html__('What you can do now:', 's-edv-mail') . '</p><ol class="s-edv-mail-steps">';
            foreach ((array) $help['steps'] as $step) {
                echo '<li>' . esc_html((string) $step) . '</li>';
            }
            echo '</ol>';
        }
        // The raw answer of a server is shown to the people who run the installation, not to site administrators of a network.
        if (($help['technical'] ?? '') !== '' && (!is_multisite() || current_user_can('manage_network_options'))) {
            echo '<details class="s-edv-mail-technical"><summary>' . esc_html__('Technical answer for the provider or hosting company', 's-edv-mail')
                . '</summary><pre class="s-edv-mail-source">' . esc_textarea((string) $help['technical']) . '</pre></details>';
        }
    }

    /**
     * Query value for display, for example a filter or a page number.
     */
    public static function query(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter.
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
    }

    /**
     * Shows a UTC time from the database in the time zone and format of the website.
     */
    public static function time(string $utc): string
    {
        $time = strtotime($utc . ' UTC');
        return $time === false ? $utc : (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
    }

    /**
     * Shows a UTC day such as 2026-12-31 in the date format of the website.
     */
    public static function day(string $day): string
    {
        return (string) wp_date(get_option('date_format'), (int) strtotime($day . ' UTC'), new \DateTimeZone('UTC'));
    }

    /**
     * Prints the frame of every screen with header, tabs and notices, and the current screen inside it.
     */
    public static function render(): void
    {
        self::authorize();
        $current = self::current() ?: self::SETUP;
        $pages = self::pages();
        $active = Transport::active();
        $state = match (true) {
            $active => __('Sending is on', 's-edv-mail'),
            // Every saved setup has a sender address.
            Settings::get()['from'] === '' => __('Not set up yet', 's-edv-mail'),
            default => __('Sending is off', 's-edv-mail'),
        };
        self::$notices = Flash::take(get_current_user_id());
        if ($current !== self::SETUP) {
            // Only the setup has cards for notices.
            self::$notices = array_map(static fn(array $flash): array => ['place' => ''] + $flash, self::$notices);
        }
        ?>
        <div class="wrap s-edv-mail">
            <header class="s-edv-mail-header">
                <img class="s-edv-mail-logo" src="<?php echo esc_url(plugins_url('assets/logo.svg', PLUGIN_FILE)); ?>" alt="" width="40" height="40">
                <div class="s-edv-mail-title">
                    <h1>Mail by Schönfelder EDV</h1>
                    <p><?php echo esc_html($pages[$current][0]); ?></p>
                </div>
                <span class="s-edv-mail-pill <?php echo $active ? 'is-on' : 'is-off'; ?>">
                    <?php echo esc_html($state); ?>
                </span>
            </header>
            <hr class="wp-header-end">
            <nav class="nav-tab-wrapper s-edv-mail-tabs" aria-label="Mail by Schönfelder EDV">
                <?php foreach ($pages as $slug => [$title]) : ?>
                    <a class="nav-tab <?php echo $slug === $current ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(self::url($slug)); ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html($title); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php Overview::line(); ?>
            <?php self::notices(''); ?>
            <?php foreach (Health::problems() as $problem) : ?>
                <div class="notice notice-warning"><p><?php echo esc_html($problem); ?></p></div>
            <?php endforeach; ?>
            <?php call_user_func($pages[$current][1]); ?>
            <footer class="s-edv-mail-footer">
                <?php
                printf(
                    /* translators: 1: plugin version, 2: link to the developer. */
                    esc_html__('Version %1$s · developed by %2$s', 's-edv-mail'),
                    esc_html(VERSION),
                    '<a href="https://schoenfelder-edv.de/" target="_blank" rel="noopener noreferrer">Schönfelder EDV</a>'
                );
                ?>
            </footer>
        </div>
        <?php
    }
}
