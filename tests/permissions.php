<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail\Tests;

use SchoenfelderEDV\Mail\Actions;
use SchoenfelderEDV\Mail\Delivery;
use SchoenfelderEDV\Mail\Settings;

// The form handlers are only loaded in the dashboard.
define('WP_ADMIN', true);
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

/**
 * Runs a form handler as this user and returns the status and the text with which the request ends.
 */
function outcome(callable $handler, int $user): string
{
    wp_set_current_user($user);
    try {
        $handler();
    } catch (\RuntimeException $ended) {
        return $ended->getCode() . ' ' . $ended->getMessage();
    }
    return 'not ended';
}

add_filter(
    'wp_die_handler',
    static fn(): callable => static function ($message, $title = '', $arguments = []): void {
        throw new \RuntimeException((string) $message, (int) ($arguments['response'] ?? 500));
    },
);
add_filter('wp_redirect', static function (): void {
    throw new \RuntimeException('redirected', 302);
});

reset_plugin();
// Left behind when an earlier run was interrupted.
wp_delete_user((int) username_exists('s-edv-mail-editor'));
$editor = wp_insert_user([
    'user_login' => 's-edv-mail-editor',
    'user_pass' => wp_generate_password(),
    'user_email' => 'editor@example.test',
    'role' => 'editor',
]);
check(
    'a single website is managed by its administrators',
    Settings::capability() === 'manage_options' &&
        user_can(1, Settings::capability()) &&
        !user_can($editor, Settings::capability()),
);

$handlers = array_diff(
    array_map(
        static fn(\ReflectionMethod $method): string => $method->isPublic() ? $method->getName() : '',
        (new \ReflectionClass(Actions::class))->getMethods(),
    ),
    ['', 'register'],
);
check(
    'the form handlers are found',
    in_array('save', $handlers, true) && in_array('export', $handlers, true) && in_array('csv', $handlers, true),
    $handlers,
);
foreach ($handlers as $handler) {
    // The text tells a missing permission from a missing nonce, which also ends with status 403.
    $refused =
        '403 You are not allowed to manage ' .
        ($handler === 'network' ? 'the network settings.' : 'Mail by Schönfelder EDV.');
    check(
        "$handler: refused for an editor and for a visitor",
        outcome([Actions::class, $handler], $editor) === $refused &&
            outcome([Actions::class, $handler], 0) === $refused,
    );
}

$_POST = ['section' => 'setup', 's_edv_mail' => service_setup()];
check(
    'without a valid nonce nothing is saved',
    str_starts_with(outcome([Actions::class, 'save'], 1), '403 ') && !Settings::enabled(),
);
wp_set_current_user(1);
$_REQUEST['_wpnonce'] = wp_create_nonce('s_edv_mail_save');
check(
    'with it the administrator can save',
    outcome([Actions::class, 'save'], 1) === '302 redirected' && Settings::enabled(),
);
$_POST = $_REQUEST = [];

// Delivery feedback of a mail service
wp_set_current_user(0);
$token = Delivery::generate();
$request = new \WP_REST_Request('POST', '/s-edv-mail/v1/delivery');
$request->set_header('Authorization', 'Bearer ' . $token);
check('feedback is refused without HTTPS', !Delivery::authorize($request));
$_SERVER['HTTPS'] = 'on';
check('feedback is accepted with the token', Delivery::authorize($request));
check(
    'only a hash of the token is stored',
    !str_contains(serialize(wp_load_alloptions()) . get_option('s_edv_mail_delivery_token'), $token),
);
$request->set_header('Authorization', 'Bearer ' . strrev($token));
check('feedback is refused with a wrong token', !Delivery::authorize($request));
Delivery::revoke();
$request->set_header('Authorization', 'Bearer ' . $token);
check('feedback is refused after the token was withdrawn', !Delivery::authorize($request));
unset($_SERVER['HTTPS']);

wp_delete_user($editor);
finish();
