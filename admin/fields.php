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
     * Opens a form for admin-post.php with its action, nonce and hidden fields. The caller closes the form.
     */
    public static function form_open(string $action, string $nonce, array $hidden = []): void
    {
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <?php wp_nonce_field($nonce); ?>
            <?php foreach ($hidden as $name => $value) : ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
            <?php endforeach; ?>
        <?php
    }

    /**
     * Opens a card. A step number shows the order in which a screen is filled in.
     */
    public static function card_open(string $title, string $intro = '', string $help = '', int $step = 0, string $id = ''): void
    {
        ?>
        <section class="s-edv-mail-card"<?php echo $id !== '' ? ' id="' . esc_attr($id) . '"' : ''; ?>>
            <h2>
                <?php
                if ($step > 0) {
                    echo '<span class="s-edv-mail-step" aria-hidden="true">' . esc_html((string) $step) . '</span>';
                }
                echo esc_html($title);
                if ($help !== '') {
                    Help::button($help);
                }
                ?>
            </h2>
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
     * Prints a table row with an input field. $args may set the CSS classes, type, limits, placeholder, help topic and
     * description.
     */
    public static function text(string $name, string $label, $value, array $args = []): void
    {
        $id = self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php self::help($args); ?></th>
            <td>
                <input class="<?php echo esc_attr($args['class'] ?? 'regular-text'); ?>" id="<?php echo esc_attr($id); ?>"
                    name="<?php echo esc_attr($name); ?>" type="<?php echo esc_attr($args['type'] ?? 'text'); ?>"
                    value="<?php echo esc_textarea((string) $value); // esc_attr() would leave entities in the value as they are and change them with the next save. ?>" placeholder="<?php echo esc_attr($args['placeholder'] ?? ''); ?>"
                    autocomplete="off" spellcheck="false"<?php echo isset($args['min']) ? ' min="' . esc_attr((string) $args['min']) . '"' : ''; ?><?php echo isset($args['max']) ? ' max="' . esc_attr((string) $args['max']) . '"' : ''; ?><?php echo !empty($args['suggested']) ? ' data-suggested="1"' : ''; ?><?php self::described($id, $args); ?>>
                <?php self::description($args['description'] ?? '', $id); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Password style field. The saved value is never printed, an empty field keeps it.
     */
    public static function secret(string $name, string $label, bool $saved, array $args = []): void
    {
        $id = self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php self::help($args); ?></th>
            <td>
                <input class="regular-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" type="password"
                    value="" autocomplete="new-password" spellcheck="false"
                    placeholder="<?php echo esc_attr($saved ? __('Saved. Leave empty to keep it.', 's-edv-mail') : ''); ?>"<?php self::described($id, $args); ?>>
                <?php if ($saved) : ?>
                    <span class="s-edv-mail-badge is-good"><?php esc_html_e('Saved encrypted', 's-edv-mail'); ?></span>
                <?php endif; ?>
                <?php if ($saved && isset($args['remove'])) : ?>
                    <label class="s-edv-mail-inline"><input type="checkbox" name="<?php echo esc_attr($args['remove']); ?>" value="1"> <?php esc_html_e('Remove', 's-edv-mail'); ?></label>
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
    public static function options(string $name, array $options, $selected, string $id = '', string $label = '', string $class = '', array $args = []): void
    {
        ?>
        <select name="<?php echo esc_attr($name); ?>"<?php echo $id !== '' ? ' id="' . esc_attr($id) . '"' : ''; ?><?php echo $label !== '' ? ' aria-label="' . esc_attr($label) . '"' : ''; ?><?php echo $class !== '' ? ' class="' . esc_attr($class) . '"' : ''; ?><?php self::described($id, $args); ?>>
            <?php foreach ($options as $value => $text) : ?>
                <option value="<?php echo esc_attr((string) $value); ?>" <?php selected((string) $selected, (string) $value); ?>><?php echo esc_html($text); ?></option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    /**
     * Prints a table row with a checkbox. $label stands in the heading column, $text next to the box.
     */
    public static function checkbox(string $name, string $label, string $text, bool $checked, array $args = []): void
    {
        $id = self::id($name);
        ?>
        <tr class="<?php echo esc_attr($args['row'] ?? ''); ?>">
            <th scope="row"><?php echo esc_html($label); ?></th>
            <td>
                <label><input type="checkbox" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($args['value'] ?? '1'); ?>" <?php checked($checked); ?><?php self::described($id, $args); ?>> <?php echo esc_html($text); ?></label>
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
    public static function port(string $name, $port, string $encryption, string $row = '', string $description = ''): void
    {
        $pairs = [
            '587-tls' => __('587 with STARTTLS (most providers)', 's-edv-mail'),
            '465-ssl' => __('465 with SSL/TLS', 's-edv-mail'),
        ];
        $pair = $port . '-' . $encryption;
        self::select($name . '[pair]', __('Port and encryption', 's-edv-mail'), $pairs + ['' => __('Other port', 's-edv-mail')], isset($pairs[$pair]) ? $pair : '', [
            'row' => $row . ' hide-if-no-js',
            'class' => 's-edv-mail-pair',
            'help' => 'encryption',
            'description' => __('If your provider names no port, keep 587. With STARTTLS and SSL/TLS the server’s certificate is always checked.', 's-edv-mail'),
        ]);
        $row .= ' s-edv-mail-other-port';
        self::text($name . '[port]', __('Port', 's-edv-mail'), $port, ['row' => $row, 'type' => 'number', 'class' => 'small-text', 'min' => 1, 'max' => 65535, 'description' => $description]);
        self::select($name . '[encryption]', __('Encryption', 's-edv-mail'), self::encryption_options(), $encryption, ['row' => $row]);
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
