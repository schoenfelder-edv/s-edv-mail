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
    public const OVERVIEW = 's-edv-mail';
    public const SETUP = 's-edv-mail-setup';
    public const CONNECTIONS = 's-edv-mail-connections';
    public const LOG = 's-edv-mail-log';
    public const REPORTS = 's-edv-mail-reports';
    public const ALERTS = 's-edv-mail-alerts';
    public const OPTIONS = 's-edv-mail-options';

    /**
     * The screens only the expert view shows.
     */
    public const EXPERT = [self::CONNECTIONS => true, self::REPORTS => true];

    /**
     * Messages for the screen that is being shown.
     */
    private static array $notices = [];

    private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M17.91 2.09 9.22 5.14 12.82 6.74zM17.91 2.09 13.3 7.18 14.86 10.78zM7.69 6.13 2.13 8.07 4.44 9.1zM7.69 6.13 4.74 9.38 5.74 11.69zM14.12 12.21 8.56 14.15 10.87 15.18zM14.12 12.21 11.17 15.46 12.17 17.77z"/></svg>';

    /**
     * Adds the menus, the link and the notice in the plugin list, the assets and the form handlers.
     */
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('network_admin_menu', static function (): void {
            add_submenu_page(
                'settings.php',
                'Mail by Schönfelder EDV',
                'S-EDV Mail',
                'manage_network_options',
                self::SETUP,
                [OptionsPage::class, 'network'],
            );
        });
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_filter('plugin_action_links_' . plugin_basename(PLUGIN_FILE), static function (array $links): array {
            if (!current_user_can(Settings::capability())) {
                return $links;
            }
            $label = self::untouched() ? __('Set up', 's-edv-mail') : __('Settings', 's-edv-mail');
            array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url(self::url(self::SETUP)), esc_html($label)));
            return $links;
        });
        add_action('load-plugins.php', static function (): void {
            add_action('admin_notices', [self::class, 'welcome']);
        });
        Actions::register();
    }

    /**
     * True as long as no setup has been saved for this website. Every saved one has a sender address. The defaults of a network
     * do not count.
     */
    public static function untouched(): bool
    {
        return (get_option(Settings::OPTION)['from'] ?? '') === '';
    }

    /**
     * Prints on the screen with the plugins that nothing is sent yet and where to go on, until a setup is saved.
     */
    public static function welcome(): void
    {
        if (!self::untouched() || !current_user_can(Settings::capability())) {
            return;
        }
        ?>
        <div class="notice notice-info is-dismissible">
            <p><?php esc_html_e('Mail by Schönfelder EDV is active, but it does not send yet. Next step: connect your mailbox.', 's-edv-mail'); ?></p>
            <p><a class="button button-primary" href="<?php echo esc_url(self::url(self::SETUP)); ?>"><?php esc_html_e('Set up now', 's-edv-mail'); ?></a></p>
        </div>
        <?php
    }

    /**
     * The screens of the plugin by menu slug, each with its title and the function that renders it. The order is the one of the
     * tabs and the menu: first what is set up, then what is looked up, the details last.
     */
    public static function pages(): array
    {
        return [
            self::OVERVIEW => [__('Overview', 's-edv-mail'), [GuidePage::class, 'overview']],
            self::SETUP => [
                __('Setup', 's-edv-mail'),
                View::simple() ? [GuidePage::class, 'render'] : [SetupPage::class, 'setup'],
            ],
            self::CONNECTIONS => [__('Connections', 's-edv-mail'), [SetupPage::class, 'connections']],
            self::ALERTS => [__('Alerts', 's-edv-mail'), [OptionsPage::class, 'alerts']],
            self::LOG => [__('Email log', 's-edv-mail'), [LogPage::class, 'log']],
            self::REPORTS => [__('Reports', 's-edv-mail'), [LogPage::class, 'reports']],
            self::OPTIONS => [__('Options', 's-edv-mail'), [OptionsPage::class, 'options']],
        ];
    }

    /**
     * The screens the current user sees as tabs and in the menu. The expert view adds two. In the simple view these are only
     * added while they are open, so that links to them keep working.
     */
    private static function visible(): array
    {
        $pages = self::pages();
        return View::simple()
            ? array_diff_key($pages, array_diff_key(self::EXPERT, [self::current() => true]))
            : $pages;
    }

    /**
     * Adds the menu with one entry for each screen.
     */
    public static function menu(): void
    {
        add_menu_page(
            'S-EDV Mail',
            'S-EDV Mail',
            Settings::capability(),
            self::OVERVIEW,
            [self::class, 'render'],
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icons are passed as a data URI.
            'data:image/svg+xml;base64,' . base64_encode(self::MENU_ICON),
            81,
        );
        foreach (self::visible() as $slug => [$title]) {
            add_submenu_page(
                self::OVERVIEW,
                $title . ' · S-EDV Mail',
                $title,
                Settings::capability(),
                $slug,
                [self::class, 'render'],
            );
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
        wp_enqueue_style(
            's-edv-mail',
            plugins_url('assets/admin.css', PLUGIN_FILE),
            [],
            self::file_version('admin.css'),
        );
        wp_enqueue_script(
            's-edv-mail',
            plugins_url('assets/admin.js', PLUGIN_FILE),
            [],
            self::file_version('admin.js'),
            true,
        );
        $lost = [];
        foreach (self::current() === self::OPTIONS ? Settings::RETENTION : [] as $days) {
            $waiting = max(0, Queue::lost_with($days));
            $entries = $days < Settings::retention() ? Log::older_than($days) : 0;
            if ($entries === null || $waiting + $entries > 0) {
                $text = match (true) {
                    $entries === null => __('Older entries of the email log are deleted permanently at once.', 's-edv-mail') . ' ',
                    $entries > 0 => sprintf(
                        /* translators: %s: number of entries. */
                        _n('%s entry of the email log is deleted permanently at once.', '%s entries of the email log are deleted permanently at once.', $entries, 's-edv-mail'),
                        number_format_i18n($entries),
                    ) . ' ',
                    default => '',
                };
                $text .= $waiting > 0 ? Queue::lost_text($waiting) . ' ' : '';
                $lost[$days] = [
                    'count' => $waiting > 0 ? $waiting : '',
                    'question' => $text . __('Shorten the storage time all the same?', 's-edv-mail'),
                ];
            }
        }
        wp_localize_script('s-edv-mail', 'sEdvMail', [
            'lost' => $lost,
            'presets' => SetupPage::presets(),
            'services' => Providers::all(),
            'copied' => __('Copied', 's-edv-mail'),
            'show' => __('Show', 's-edv-mail'),
            'hide' => __('Hide', 's-edv-mail'),
            'busy' => __('One moment. This can take longer with a slow mail server.', 's-edv-mail'),
            /* translators: %d: number of selected entries. */
            'confirmResend' => __('Send the selected emails to their recipients again? Selected: %d', 's-edv-mail'),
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
        return add_query_arg(
            ['page' => $page] + array_map(static fn($value): string => rawurlencode((string) $value), $args),
            admin_url('admin.php'),
        );
    }

    /**
     * Address and label of the button that leads to the place where a problem is solved, by the short name in the key place of
     * a help. Empty for an unknown name and for the blocked addresses if there are none.
     */
    public static function place(string $place): array
    {
        return match ($place) {
            // In the expert view the link leads to the first field, so on the same screen the notice with the steps stays.
            'setup' => [
                View::simple()
                    ? GuidePage::step_url(self::SETUP, 'sender')
                    : self::url(self::SETUP) . '#s-edv-mail-s_edv_mail-mailer',
                __('Open the setup', 's-edv-mail'),
            ],
            'connections' => [self::url(self::CONNECTIONS), __('Open the connections', 's-edv-mail')],
            'limit' => [self::url(self::OPTIONS) . '#s-edv-mail-limit', __('Change the send limit', 's-edv-mail')],
            'archive' => [self::url(self::OPTIONS), __('Set up the archive', 's-edv-mail')],
            'blocked' => Blocked::total() > 0
                ? [self::url(self::LOG) . '#s-edv-mail-blocked', __('Show blocked addresses', 's-edv-mail')]
                : [],
            'dns' => [self::url(self::OVERVIEW) . '#s-edv-mail-dns', __('Show the DNS records', 's-edv-mail')],
            'alerts' => [self::url(self::ALERTS), __('Open the alerts', 's-edv-mail')],
            default => [],
        };
    }

    /**
     * What is open on a screen, for a form that returns to it: the list or an entry of the log, a step of the setup with the
     * chosen provider and sign-in, or the connection to test. $read returns the text of a field, from the address of the page
     * or from the form.
     */
    public static function position(callable $read): array
    {
        $open = array_map(static fn(string $number): string => (string) absint($read($number)), [
            'entry' => 'entry',
            'setup' => 'setup',
        ]);
        foreach (['step', 'provider', 'service', 'auth', 'via', 'renew', 'steps'] as $name) {
            $open[$name] = sanitize_key($read($name));
        }
        return LogPage::view($read) + array_filter($open);
    }

    /**
     * Ends the request with status 403 unless the user may manage the plugin.
     */
    public static function authorize(): void
    {
        if (!current_user_can(Settings::capability())) {
            wp_die(esc_html__('You are not allowed to manage Mail by Schönfelder EDV.', 's-edv-mail'), '', [
                'response' => 403,
            ]);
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
     * Prints the notices for one place, an empty string stands for the top of the screen. The script moves the focus to the
     * first one, so the result of a form is read out and the keyboard goes on from there.
     */
    public static function notices(string $place): void
    {
        foreach (self::$notices as $flash) {
            if (($flash['place'] ?? '') !== $place) {
                continue;
            }
            // WordPress moves every notice without the class inline to the top of the screen, and a moved one loses the focus.
            ?>
            <div class="notice notice-<?php echo esc_attr($flash['type']); ?> is-dismissible inline s-edv-mail-flash<?php echo empty($flash['help']) ? '' : ' s-edv-mail-help'; ?>" tabindex="-1">
                <p><?php echo esc_html($flash['message']); ?></p>
                <?php self::help((array) ($flash['help'] ?? [])); ?>
            </div>
            <?php
        }
    }

    /**
     * Prints an explanation: what happened, the steps of the attempt, what to do now with one button that leads there, and the
     * technical answer.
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
                echo '<li class="is-' .
                    esc_attr($stage['state']) .
                    '">' .
                    esc_html($stage['label']) .
                    ' <span class="screen-reader-text">(' .
                    esc_html($stage['text']) .
                    ')</span></li>';
            }
            echo '</ol>';
        }
        if (!empty($help['steps'])) {
            echo '<p class="s-edv-mail-help-lead">' .
                esc_html__('What you can do now:', 's-edv-mail') .
                '</p><ol class="s-edv-mail-steps">';
            foreach ((array) $help['steps'] as $step) {
                echo '<li>' . esc_html((string) $step) . '</li>';
            }
            echo '</ol>';
        }
        $place = self::place((string) ($help['place'] ?? ''));
        if ($place !== []) {
            echo '<p><a class="button" href="' . esc_url($place[0]) . '">' . esc_html($place[1]) . '</a></p>';
        }
        // The raw answer of a server is shown to the people who run the installation, not to site administrators of a network.
        if (($help['technical'] ?? '') !== '' && (!is_multisite() || current_user_can('manage_network_options'))) {
            echo '<details class="s-edv-mail-technical"><summary>' .
                esc_html__('Technical answer for the mail provider or hosting provider', 's-edv-mail') .
                '</summary><pre class="s-edv-mail-source">' .
                esc_textarea((string) $help['technical']) .
                '</pre><button type="button" class="button hide-if-no-js s-edv-mail-copy">' .
                esc_html__('Copy for the provider', 's-edv-mail') .
                '</button></details>';
        }
    }

    /**
     * Query value for display, for example a filter or a page number. Of an address that is copied together with its name only
     * the address stays, because WordPress takes the angle brackets for HTML and deletes it.
     */
    public static function query(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only view parameter, sanitized below.
        $value = isset($_GET[$key]) && is_string($_GET[$key]) ? wp_unslash($_GET[$key]) : '';
        return sanitize_text_field((string) preg_replace('/^.*<([^<>\s]+@[^<>\s]+)>.*$/s', '$1', $value));
    }

    /**
     * Shows a UTC time from the database in the time zone and format of the website.
     */
    public static function time(string $utc): string
    {
        $time = strtotime($utc . ' UTC');
        return $time === false
            ? $utc
            : (string) wp_date(Settings::date_format() . ' ' . Settings::time_format(), $time);
    }

    /**
     * Shows a UTC day such as 2026-12-31 in the date format of the website.
     */
    public static function day(string $day): string
    {
        return (string) wp_date(Settings::date_format(), (int) strtotime($day . ' UTC'), new \DateTimeZone('UTC'));
    }

    /**
     * Other active mail plugins that can be deactivated on this website, their names by plugin file. One that is active in the
     * whole network is not among them.
     */
    public static function deactivatable_rivals(): array
    {
        return array_filter(
            Health::rivals(),
            static fn(string $file): bool => !is_plugin_active_for_network($file),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * How the sending goes in a few words, with the CSS class for its colour.
     */
    private static function state(): array
    {
        if (!Settings::enabled()) {
            return [
                self::untouched() ? __('Not set up yet', 's-edv-mail') : __('Sending is off', 's-edv-mail'),
                'is-off',
            ];
        }
        if (Settings::ready() && SiteCopy::held()) {
            return [__('Sending is paused', 's-edv-mail'), 'is-off'];
        }
        return match (Health::delivery()['state']) {
            'bad' => [__('Sending is failing', 's-edv-mail'), 'is-bad'],
            'new' => [__('On, not confirmed yet', 's-edv-mail'), 'is-warn'],
            default => [__('Sending is on', 's-edv-mail'), 'is-on'],
        };
    }

    /**
     * Prints the head of every screen: name, state, the switch between the views and the tabs.
     */
    private static function header(array $pages, string $current): void
    {
        [$state, $class] = self::state();
        ?>
        <header class="s-edv-mail-header">
            <img class="s-edv-mail-logo" src="<?php echo esc_url(plugins_url('assets/logo.svg', PLUGIN_FILE)); ?>" alt="" width="36" height="36">
            <h1>S-EDV Mail</h1>
            <span class="s-edv-mail-pill <?php echo esc_attr($class); ?>"><?php echo esc_html($state); ?></span>
            <?php View::buttons($current); ?>
            <nav class="nav-tab-wrapper s-edv-mail-tabs" aria-label="S-EDV Mail">
                <?php foreach ($pages as $slug => [$title]) : ?>
                    <a class="nav-tab <?php echo $slug === $current ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(self::url($slug)); ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html($title); ?></a>
                <?php endforeach; ?>
            </nav>
        </header>
        <?php
    }

    /**
     * Prints below the problem with other mail plugins the button that deactivates them, or where that is done if they are
     * active in the whole network.
     */
    private static function rivals(string $current): void
    {
        $rivals = self::deactivatable_rivals();
        if ($rivals === []) {
            echo '<p>' .
                esc_html__('Plugins that are active in the whole network can only be deactivated in the network administration under Plugins.', 's-edv-mail') .
                '</p>';
            return;
        }
        Fields::form_open(
            's_edv_mail_rivals',
            's_edv_mail_rivals',
            ['page' => $current] + self::position([self::class, 'query']),
        );
        echo '<p>';
        submit_button(
            /* translators: %s: names of plugins. */
            sprintf(__('Deactivate %s now', 's-edv-mail'), implode(', ', $rivals)),
            'secondary',
            'submit',
            false,
        );
        echo '</p></form>';
    }

    /**
     * True where the simple view points to the expert view: on the options, and on the setup once it is complete.
     */
    private static function names_expert_view(string $current): bool
    {
        return View::simple() &&
            ($current === self::OPTIONS ||
                ($current === self::SETUP &&
                    Transport::active() &&
                    in_array(self::query('step'), ['', 'sender'], true)));
    }

    /**
     * The place of the notices that a card on this screen shows: a step of the setup, which can also stand on the overview, or
     * the cards that try a connection. Empty if the screen has none.
     */
    private static function card(string $current): string
    {
        return match (true) {
            $current === self::SETUP, $current === self::OVERVIEW && GuidePage::on_overview() => 'test',
            $current === self::CONNECTIONS => 'route',
            default => '',
        };
    }

    /**
     * Prints the frame of every screen with header, tabs and notices, and the current screen inside it. As long as sending is
     * off there is nothing to sum up, so the setup stands in place of the overview.
     */
    public static function render(): void
    {
        self::authorize();
        $current = self::current() ?: self::OVERVIEW;
        $pages = self::visible();
        if (!Transport::active()) {
            $current = $current === self::OVERVIEW ? self::SETUP : $current;
            unset($pages[self::OVERVIEW]);
        }
        $renewing = $current === self::SETUP ? RenewPage::place() : '';
        $card = self::card($current);
        // A notice for a card that this screen does not have stands at the top.
        self::$notices = array_map(
            static fn(array $flash): array => ['place' => ($flash['place'] ?? '') === $card ? $card : ''] + $flash,
            Flash::take(get_current_user_id()),
        );
        ?>
        <div class="wrap s-edv-mail">
            <?php self::header($pages, $current); ?>
            <hr class="wp-header-end">
            <?php Overview::line(); ?>
            <?php self::notices(''); ?>
            <?php foreach (array_diff_key(Health::problems(), $renewing !== '' ? ['renew' => ''] : []) as $key => $problem) : ?>
                <div class="notice notice-warning inline">
                    <p><?php echo esc_html($problem); ?></p>
                    <?php
                    if ($key === 'rivals' && current_user_can('deactivate_plugins')) {
                        self::rivals($current);
                    }
                    if ($key === 'renew') {
                        echo '<p><a class="button button-primary" href="' .
                            esc_url(RenewPage::url()) .
                            '">' .
                            esc_html__('Solve this now', 's-edv-mail') .
                            '</a></p>';
                    }
                    ?>
                </div>
            <?php endforeach; ?>
            <?php $renewing !== '' ? RenewPage::render($renewing) : call_user_func($pages[$current][1]); ?>
            <?php if ($renewing === '' && self::names_expert_view($current)) : ?>
                <p class="s-edv-mail-muted"><?php esc_html_e('The expert view shows more settings: additional connections, routing rules, send limit and reports.', 's-edv-mail'); ?></p>
            <?php endif; ?>
            <footer class="s-edv-mail-footer">
                <?php
                printf(
    /* translators: 1: plugin version, 2: link to the developer. */
                    esc_html__('Version %1$s · developed by %2$s', 's-edv-mail'),
                    esc_html(VERSION),
                    '<a href="https://schoenfelder-edv.de/" target="_blank" rel="noopener noreferrer">Schönfelder EDV</a>',
                );
                echo ' · ' . wp_kses_post(Health::report_link());
                ?>
            </footer>
        </div>
        <?php
    }
}
