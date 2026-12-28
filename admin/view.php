<?php

/**
 * Mail by Schönfelder EDV
 * Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
 */

namespace SchoenfelderEDV\Mail;

defined('ABSPATH') || exit;

/**
 * The two views of the settings screens. “Simple” leads through the setup and leaves the special fields out, “Expert” shows
 * everything. Every user chooses for themselves. The view only changes what is shown, all settings stay in effect.
 */
final class View
{
    private const META = 's_edv_mail_view';
    private const EXPERT = 'expert';

    /**
     * True if the current user sees the simple view, which is the one everybody starts with.
     */
    public static function simple(): bool
    {
        return get_user_meta(get_current_user_id(), self::META, true) !== self::EXPERT;
    }

    /**
     * Stores the view of the current user.
     */
    public static function choose(bool $expert): void
    {
        update_user_meta(get_current_user_id(), self::META, $expert ? self::EXPERT : 'simple');
    }

    /**
     * Prints the switch between the two views. $page is the screen to return to, with what is open on it.
     */
    public static function buttons(string $page): void
    {
        Fields::form_open(
            's_edv_mail_view',
            's_edv_mail_view',
            ['page' => $page] + Admin::position([Admin::class, 'query']),
        );
        ?>
            <div class="s-edv-mail-views" id="s-edv-mail-view" role="group" aria-label="<?php esc_attr_e('View', 's-edv-mail'); ?>">
                <button type="submit" name="view" value="simple" aria-pressed="<?php echo self::simple() ? 'true' : 'false'; ?>"><?php esc_html_e('Simple', 's-edv-mail'); ?></button>
                <button type="submit" name="view" value="expert" aria-pressed="<?php echo self::simple() ? 'false' : 'true'; ?>"><?php esc_html_e('Expert', 's-edv-mail'); ?></button>
            </div>
        </form>
        <?php
    }

    /**
     * Opens a part of a form that only experts see. In the simple view it is hidden, not left out, so saving keeps its values.
     * The caller closes the element.
     */
    public static function expert_open(): void
    {
        echo self::simple() ? '<div hidden>' : '<div>';
    }
}
