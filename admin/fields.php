<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * Form building blocks for the settings screens.
 */
final class Fields
{
    /**
     * Element ID for a field name: s_edv_mail[host] becomes s-edv-mail-s_edv_mail-host. The script finds the fields by
     * it.
     */
    private static function id(string $name): string
    {
        return 's-edv-mail-' . trim((string) preg_replace('/[^a-z0-9_]+/', '-', strtolower($name)), '-');
    }

    /**
     * Opens a form for admin-post.php with its action, nonce and hidden fields. The caller closes the form. After a step back
     * the browser would restore choices and ticks without the fields that depend on them, so this is turned off.
     */
    public static function form_open(string $action, string $nonce, array $hidden = []): void
    {
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" autocomplete="off">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <?php wp_nonce_field($nonce); ?>
            <?php foreach ($hidden as $name => $value) : ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_textarea((string) $value); // esc_attr() would leave entities in the value as they are. ?>">
            <?php endforeach; ?>
        <?php
    }

    /**
     * Opens a card. A step number shows the order in which a screen is filled in. The help button stands next to the heading
     * and not in it, so that screen readers read the heading alone.
     */
    public static function card_open(
        string $title,
        string $intro = '',
        string $help = '',
        int $step = 0,
        string $id = '',
    ): void {
        ?>
        <section class="s-edv-mail-card"<?php echo $id !== '' ? ' id="' . esc_attr($id) . '"' : ''; ?>>
            <div class="s-edv-mail-head">
                <h2>
                    <?php if ($step > 0) : ?>
                        <span class="s-edv-mail-step"><?php echo esc_html((string) $step); ?></span>
                    <?php endif; ?>
                    <?php echo esc_html($title); ?>
                </h2>
                <?php Help::button($help); ?>
            </div>
            <?php if ($intro !== '') : ?>
                <p class="s-edv-mail-intro"><?php echo esc_html($intro); ?></p>
            <?php endif; ?>
        <?php
    }

    /**
     * Closes a card opened with card_open().
     */
    public static function card_close(): void
    {
        echo '</section>';
    }

    /**
     * Opens a card that is folded up at first, for what few websites need. Its head shows the title and $state, so the state
     * can be read without opening it. $problem marks a state that needs attention. $open shows the content at once. The
     * script opens the card for a link to $id or to something in it, and for a field in it that the browser refuses.
     */
    public static function fold_open(
        string $title,
        string $intro,
        string $help,
        bool $open,
        string $state = '',
        string $id = '',
        bool $problem = false,
    ): void {
        ?>
        <details class="s-edv-mail-card"<?php echo $id !== '' ? ' id="' . esc_attr($id) . '"' : ''; ?><?php echo $open ? ' open' : ''; ?>>
            <summary>
                <h2><?php echo esc_html($title); ?></h2>
                <?php if ($state !== '') : ?>
                    <span class="s-edv-mail-state<?php echo $problem ? ' is-bad' : ''; ?>"><?php echo esc_html($state); ?></span>
                <?php endif; ?>
            </summary>
            <?php if ($intro !== '' || $help !== '') : ?>
                <p class="s-edv-mail-intro"><?php echo esc_html($intro); ?><?php Help::button($help); ?></p>
            <?php endif; ?>
        <?php
    }

    /**
     * Closes a card opened with fold_open().
     */
    public static function fold_close(): void
    {
        echo '</details>';
    }

    /**
     * Prints the help button of a field if its arguments name a help topic.
     */
    private static function help(array $args): void
    {
        if (!empty($args['help'])) {
            Help::button((string) $args['help']);
        }
    }

    /**
     * Prints the text below a field, under the ID that described() refers to.
     */
    private static function description(string $text, string $field): void
    {
        if ($text !== '') {
            echo '<p class="description" id="' . esc_attr($field) . '-description">' . esc_html($text) . '</p>';
        }
    }

    /**
     * Connects a field with its description, so screen readers read both.
     */
    private static function described(string $field, array $args): void
    {
        if (($args['description'] ?? '') !== '') {
            echo ' aria-describedby="' . esc_attr($field) . '-description"';
        }
    }

    /**
     * Prints a table row with an input field. $args may set the CSS classes, type, limits, placeholder, help topic,
     * description and whether the field is required, and an ID where the same field name occurs twice on a screen.
     */
    public static function text(string $name, string $label, $value, array $args = []): void
    {
        $id = $args['id'] ?? self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php self::help($args); ?></th>
            <td>
                <input class="<?php echo esc_attr($args['class'] ?? 'regular-text'); ?>" id="<?php echo esc_attr($id); ?>"
                    name="<?php echo esc_attr($name); ?>" type="<?php echo esc_attr($args['type'] ?? 'text'); ?>"
                    value="<?php echo esc_textarea((string) $value); // esc_attr() would leave entities in the value as they are and change them with the next save. ?>" placeholder="<?php echo esc_attr($args['placeholder'] ?? ''); ?>"
                    autocomplete="off" spellcheck="false"<?php echo !empty($args['required']) ? ' required' : ''; ?><?php echo isset($args['min']) ? ' min="' . esc_attr((string) $args['min']) . '"' : ''; ?><?php echo isset($args['max']) ? ' max="' . esc_attr((string) $args['max']) . '"' : ''; ?><?php echo !empty($args['suggested']) ? ' data-suggested="1"' : ''; ?><?php self::described($id, $args); ?>>
                <?php self::description($args['description'] ?? '', $id); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Password style field. $sealed is the encrypted value that is saved. It is never printed, an empty field keeps it, and the
     * badge tells if the current encryption key cannot read it. $args may set the CSS classes, help topic, description, the
     * name of a box to remove the value, and whether the field is required.
     */
    public static function secret(string $name, string $label, string $sealed, array $args = []): void
    {
        $saved = $sealed !== '';
        // With a key that cannot be used nothing can be said about the saved value.
        $known = !Vault::key_invalid();
        $locked = $known && Vault::locked_out($sealed);
        $id = self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php self::help($args); ?></th>
            <td>
                <input class="regular-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" type="password"
                    value="" autocomplete="new-password" spellcheck="false"
                    placeholder="<?php echo esc_attr($saved && !$locked ? __('Saved. Leave empty to keep it.', 's-edv-mail') : ''); ?>"<?php echo !empty($args['required']) ? ' required' : ''; ?><?php self::described($id, $args); ?>>
                <?php if ($locked) : ?>
                    <span class="s-edv-mail-badge is-bad"><?php esc_html_e('No longer readable, enter it again', 's-edv-mail'); ?></span>
                <?php elseif ($saved && $known) : ?>
                    <span class="s-edv-mail-badge is-good"><?php esc_html_e('Saved encrypted', 's-edv-mail'); ?></span>
                <?php endif; ?>
                <?php if ($saved && isset($args['remove'])) : ?>
                    <label class="s-edv-mail-inline"><input type="checkbox" name="<?php echo esc_attr($args['remove']); ?>" value="1"> <?php esc_html_e('Remove', 's-edv-mail'); ?><span class="screen-reader-text">: <?php echo esc_html($label); ?></span></label>
                <?php endif; ?>
                <?php self::description($args['description'] ?? '', $id); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Prints a table row with a selection list. $options holds the labels by value, $args may set the CSS classes, help
     * topic and description.
     */
    public static function select(string $name, string $label, array $options, $selected, array $args = []): void
    {
        $id = self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php self::help($args); ?></th>
            <td>
                <?php self::options($name, $options, $selected, $id, '', $args['class'] ?? '', $args); ?>
                <?php self::description($args['description'] ?? '', $id); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Prints a selection list without a table row around it.
     */
    public static function options(
        string $name,
        array $options,
        $selected,
        string $id = '',
        string $label = '',
        string $class = '',
        array $args = [],
    ): void {
        ?>
        <select name="<?php echo esc_attr($name); ?>"<?php echo $id !== '' ? ' id="' . esc_attr($id) . '"' : ''; ?><?php echo $label !== '' ? ' aria-label="' . esc_attr($label) . '"' : ''; ?><?php echo $class !== '' ? ' class="' . esc_attr($class) . '"' : ''; ?><?php self::described($id, $args); ?>>
            <?php foreach ($options as $value => $text) : ?>
                <option value="<?php echo esc_attr((string) $value); ?>" <?php selected((string) $selected, (string) $value); ?>><?php echo esc_html($text); ?></option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    /**
     * Prints a table row with a checkbox. $label stands in the heading column, $text next to the box. $args may set the CSS
     * classes, value, description and a question for the script. With always the form sends an empty value for a box without
     * a tick, for a setting that stays as it is when its field is missing.
     */
    public static function checkbox(string $name, string $label, string $text, bool $checked, array $args = []): void
    {
        $id = self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><?php echo esc_html($label); ?></th>
            <td>
                <?php if (!empty($args['always'])) : ?>
                    <input type="hidden" name="<?php echo esc_attr($name); ?>" value="">
                <?php endif; ?>
                <label><input type="checkbox" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($args['value'] ?? '1'); ?>"<?php echo isset($args['class']) ? ' class="' . esc_attr($args['class']) . '"' : ''; ?><?php echo isset($args['question']) ? ' data-question="' . esc_attr($args['question']) . '"' : ''; ?> <?php checked($checked); ?><?php self::described($id, $args); ?>> <?php echo esc_html($text); ?></label>
                <?php self::description($args['description'] ?? '', $id); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Prints a table row that only shows a text. $badge is the CSS class that turns the text into a badge.
     */
    public static function info(string $label, string $text, string $badge = '', string $row = ''): void
    {
        ?>
        <tr class="<?php echo esc_attr($row); ?>">
            <th scope="row"><?php echo esc_html($label); ?></th>
            <td>
                <?php if ($badge !== '') : ?>
                    <span class="s-edv-mail-badge <?php echo esc_attr($badge); ?>"><?php echo esc_html($text); ?></span>
                <?php else : ?>
                    <?php echo esc_html($text); ?>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Row with an explanation instead of a field.
     */
    public static function note(string $label, string $text, string $row = '', string $class = ''): void
    {
        ?>
        <tr class="<?php echo esc_attr($row); ?>">
            <th scope="row"><?php echo esc_html($label); ?></th>
            <td><p class="<?php echo esc_attr($class !== '' ? $class : 's-edv-mail-note'); ?>"><?php echo esc_html($text); ?></p></td>
        </tr>
        <?php
    }

    /**
     * Prints the choice between the two usual pairs of port and encryption and another port. The script shows the fields
     * for port and encryption only for another port and fills them in for a pair. Only these two fields are saved.
     * $name is the common beginning of the field names, $description stands below the port.
     */
    public static function port(
        string $name,
        $port,
        string $encryption,
        string $row = '',
        string $description = '',
    ): void {
        $pairs = [
            '587-tls' => __('587 with STARTTLS (usual)', 's-edv-mail'),
            '465-ssl' => __('465 with SSL/TLS', 's-edv-mail'),
        ];
        $pair = $port . '-' . $encryption;
        self::select(
            $name . '[pair]',
            __('Port and encryption', 's-edv-mail'),
            $pairs + ['' => __('Other port', 's-edv-mail')],
            isset($pairs[$pair]) ? $pair : '',
            [
                'row' => $row . ' hide-if-no-js',
                'class' => 's-edv-mail-pair',
                'help' => 'encryption',
                'description' => __('If your provider names no port, keep 587. With STARTTLS and SSL/TLS the server’s certificate is always checked.', 's-edv-mail'),
            ],
        );
        $row .= ' s-edv-mail-other-port';
        self::text($name . '[port]', __('Port', 's-edv-mail'), $port, [
            'row' => $row,
            'type' => 'number',
            'class' => 'small-text',
            'min' => 1,
            'max' => 65535,
            'description' => $description,
        ]);
        self::select($name . '[encryption]', __('Encryption', 's-edv-mail'), self::encryption_options(), $encryption, [
            'row' => $row,
        ]);
    }

    /**
     * The kinds of encryption to choose from, with their labels.
     */
    public static function encryption_options(): array
    {
        return [
            'tls' => __('STARTTLS (usually port 587)', 's-edv-mail'),
            'ssl' => __('SSL/TLS (usually port 465)', 's-edv-mail'),
            'none' => __('None (local relay only)', 's-edv-mail'),
        ];
    }
}
