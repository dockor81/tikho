<?php
/**
 * Только для тестов: Contact Form 7 не отправляет письма, но сообщает об успешной отправке;
 * на страницах подключён jQuery, как на большинстве сайтов с конструкторами форм.
 */
add_filter('wpcf7_skip_mail', '__return_true');
add_action('wp_enqueue_scripts', static function (): void {
    wp_enqueue_script('jquery');
});
