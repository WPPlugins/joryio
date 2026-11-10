<?php
/**
 * Elementor Pro form action "Joryio" (Actions After Submit).
 *
 * Loaded only when Elementor Pro's Action_Base exists (Joryio_Forms). run()
 * builds the payload and queues it; it never adds an error to the visitor's
 * submission and never calls Joryio in the visitor's request.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Elementor_Action extends \ElementorPro\Modules\Forms\Classes\Action_Base {

    /** Every control this action adds (removed on export). */
    const CONTROLS = array(
        'joryio_list',
        'joryio_mode',
        'joryio_consent_field',
        'joryio_email_field',
        'joryio_phone_field',
        'joryio_first_name_field',
        'joryio_last_name_field',
        'joryio_attributes',
        'joryio_attribute_map',
        'joryio_channels',
        'joryio_confirm_resubscribe',
        'joryio_fixed_consent_text',
        'joryio_signup_subscribe',
        // Removed in 1.6.41; still dropped from an export of an older page.
        'joryio_text_consent_phone',
    );

    public function get_name() {
        return 'joryio';
    }

    public function get_label() {
        return 'Joryio';
    }

    /**
     * @param \ElementorPro\Modules\Forms\Widgets\Form $widget
     */
    public function register_settings_section($widget) {
        $widget->start_controls_section('section_joryio', array(
            'label' => 'Joryio',
            'condition' => array('submit_actions' => $this->get_name()),
        ));

        $widget->add_control('joryio_list', array(
            'label' => __('List', 'joryio'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'options' => Joryio_Forms::list_options(),
            'default' => '',
            'description' => __('Lists marked "double opt-in" send a confirmation email first.', 'joryio'),
        ));

        $widget->add_control('joryio_mode', array(
            'label' => __('List subscription', 'joryio'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'options' => array(
                Joryio_Forms_Payload::MODE_CONSENT => __('Only when a consent field is ticked', 'joryio'),
                Joryio_Forms_Payload::MODE_SIGNUP => __('This is a signup form (no consent checkbox)', 'joryio'),
            ),
            'default' => Joryio_Forms_Payload::MODE_CONSENT,
        ));

        // 1.6.41 (owner decision): a signup form subscribes only with this
        // switch on (off by default) and its consent text below.
        $widget->add_control('joryio_signup_subscribe', array(
            'label' => __('Subscribe visitors when they submit this form (no consent checkbox)', 'joryio'),
            'type' => \Elementor\Controls_Manager::SWITCHER,
            'default' => '',
            'return_value' => 'yes',
            'label_block' => true,
            'condition' => array('joryio_mode' => Joryio_Forms_Payload::MODE_SIGNUP),
            'description' => Joryio_Forms::signup_switch_help(),
        ));
        // Channels and the list's "covers" line: in consent mode, or in signup mode with the switch on.
        $subscribing = array(
            'relation' => 'or',
            'terms' => array(
                array('name' => 'joryio_mode', 'operator' => '!==', 'value' => Joryio_Forms_Payload::MODE_SIGNUP),
                array('name' => 'joryio_signup_subscribe', 'operator' => '===', 'value' => 'yes'),
            ),
        );

        // 1.6.38: what the consent subscribes. A list covers its own channels
        // (read-only line, from the same cached lists as the List dropdown);
        // with no list, the merchant picks the channels.
        $labels = Joryio_Forms::channel_labels();
        $channel_options = array();
        foreach (Joryio_Forms_Payload::CHANNELS as $channel) {
            $channel_options[$channel] = $labels[$channel];
        }
        $widget->add_control('joryio_channels', array(
            'label' => __('Subscribe to channels', 'joryio'),
            'type' => \Elementor\Controls_Manager::SELECT2,
            'multiple' => true,
            'label_block' => true,
            'options' => $channel_options,
            'default' => array(),
            'conditions' => array(
                'relation' => 'and',
                'terms' => array(
                    array('name' => 'joryio_list', 'operator' => '===', 'value' => ''),
                    $subscribing,
                ),
            ),
            'description' => Joryio_Forms::channels_help(),
        ));
        $n = 0;
        foreach (Joryio_Forms::list_covers() as $list_id => $text) {
            $widget->add_control('joryio_list_covers_' . $n++, array(
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => esc_html($text),
                'content_classes' => 'elementor-descriptor',
                'conditions' => array(
                    'relation' => 'and',
                    'terms' => array(
                        array('name' => 'joryio_list', 'operator' => '===', 'value' => (string) $list_id),
                        $subscribing,
                    ),
                ),
            ));
        }

        // 1.6.39: a signup form's fixed consent text (no box). 1.6.41 (owner
        // decision): with the switch on, ONE text for every channel, right
        // under the channels, required - a signup form subscribes nobody
        // without it (Email included), with a warning while it is empty. The 1.6.39 "Also subscribe SMS /
        // WhatsApp / Viber" switch is gone (Joryio_Forms::migrate_signup_rule).
        $widget->add_control('joryio_fixed_consent_text', array(
            'label' => __('Consent text shown on this form (required)', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXTAREA,
            'rows' => 2,
            'label_block' => true,
            'condition' => array('joryio_mode' => Joryio_Forms_Payload::MODE_SIGNUP, 'joryio_signup_subscribe' => 'yes'),
            'description' => Joryio_Forms::consent_text_help(),
        ));
        $widget->add_control('joryio_signup_text_missing', array(
            'type' => \Elementor\Controls_Manager::RAW_HTML,
            'raw' => esc_html(Joryio_Forms::missing_text_warning()),
            'content_classes' => 'elementor-panel-alert elementor-panel-alert-warning',
            'condition' => array(
                'joryio_mode' => Joryio_Forms_Payload::MODE_SIGNUP,
                'joryio_signup_subscribe' => 'yes',
                'joryio_fixed_consent_text' => '',
            ),
        ));

        // 1.6.43: on by default for a new action. Elementor stores no value
        // for a control left at its default, so the update first wrote an
        // explicit off ('') into every existing Joryio action that had none
        // (Joryio_Forms::migrate_resubscribe_default) - they keep their behaviour.
        $widget->add_control('joryio_confirm_resubscribe', array(
            'label' => __('Send a confirmation email before re-subscribing someone who unsubscribed', 'joryio'),
            'type' => \Elementor\Controls_Manager::SWITCHER,
            'default' => 'yes',
            'return_value' => 'yes',
            'label_block' => true,
            'description' => __('On (the default for a new form): Email waits for a click on a confirmation email (at most one a day); SMS, WhatsApp and Viber are not re-subscribed. Off: someone who unsubscribed themselves and now ticks the consent field is subscribed again at once (an opt-out made by another contact with the same email or phone always needs the confirmation), with the wording, page, time and IP address recorded - a proof of the submission, not of who typed the address. A STOP text, a spam complaint, a hard bounce or a block set by Joryio staff is never lifted, and a signup form never re-subscribes anyone.', 'joryio'),
        ));

        $widget->add_control('joryio_consent_field', array(
            'label' => __('Consent field ID', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'description' => __('The ID of the form\'s Acceptance field (Advanced tab of the field).', 'joryio'),
            'condition' => array('joryio_mode' => Joryio_Forms_Payload::MODE_CONSENT),
        ));

        // 1.6.37: the field boxes stay TEXT controls (a saved field ID keeps
        // working as it is, and an ID the list does not know can still be
        // typed); the editor script (assets/js/elementor-forms.js) lists this
        // form's own fields under each box, by label and type.
        $field_help = __('Pick one of this form\'s fields from the list, or type its ID (Advanced tab of the field).', 'joryio');

        $widget->add_control('joryio_suggest', array(
            'type' => \Elementor\Controls_Manager::BUTTON,
            'separator' => 'before',
            'label' => __('Fields', 'joryio'),
            'text' => __('Suggest from this form', 'joryio'),
            'event' => 'joryio:forms:suggest',
            'description' => __('Fills the empty boxes below from the form\'s field types and labels. Nothing is saved until you click Update.', 'joryio'),
        ));

        $widget->add_control('joryio_email_field', array(
            'label' => __('Email field', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => 'email',
            'description' => $field_help,
        ));

        $widget->add_control('joryio_phone_field', array(
            'label' => __('Phone field', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
        ));

        $widget->add_control('joryio_first_name_field', array(
            'label' => __('First name field', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
        ));

        $widget->add_control('joryio_last_name_field', array(
            'label' => __('Last name field', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
        ));

        // 1.6.37: one row per custom attribute - the Joryio attribute (picked
        // from the workspace's attributes, or a new name typed) and the form
        // field (picked from this form's fields, or an ID typed).
        $rows = new \Elementor\Repeater();
        $rows->add_control('joryio_attribute', array(
            'label' => __('Joryio attribute', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'label_block' => true,
            'description' => __('As Joryio shows it under Data > Attributes (case-sensitive). Pick one from the list or type a new name.', 'joryio'),
        ));
        $rows->add_control('joryio_field', array(
            'label' => __('Form field', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'label_block' => true,
        ));
        $widget->add_control('joryio_attribute_map', array(
            'label' => __('Custom attributes', 'joryio'),
            'type' => \Elementor\Controls_Manager::REPEATER,
            'fields' => $rows->get_controls(),
            // Escaped interpolation: the values are merchant input.
            'title_field' => '{{ joryio_attribute }} = {{ joryio_field }}',
            'prevent_empty' => false,
            'default' => array(),
            'separator' => 'before',
        ));

        $widget->add_control('joryio_refresh_attributes', array(
            'type' => \Elementor\Controls_Manager::BUTTON,
            'text' => __('Refresh attributes from Joryio', 'joryio'),
            'event' => 'joryio:forms:refresh',
            'description' => __('Fields you do not map never leave your site. A form needs an email or a phone field.', 'joryio'),
        ));

        // Lines a form saved before 1.6.37: still read, shown only while they have text.
        $widget->add_control('joryio_attributes', array(
            'label' => __('Custom attributes (saved as lines)', 'joryio'),
            'type' => \Elementor\Controls_Manager::TEXTAREA,
            'description' => __('One per line: attribute name = field ID. Rows above are the new way; these lines keep working. Empty this box to hide it.', 'joryio'),
            'condition' => array('joryio_attributes!' => ''),
        ));

        $widget->end_controls_section();
    }

    /**
     * @param \ElementorPro\Modules\Forms\Classes\Form_Record $record
     * @param \ElementorPro\Modules\Forms\Classes\Ajax_Handler $ajax_handler
     */
    public function run($record, $ajax_handler) {
        try {
            $settings = (array) $record->get('form_settings');
            $refused = array();
            $mapping = Joryio_Forms_Payload::elementor_mapping($settings, $refused);
            if ($refused) {
                joryio()->log('Elementor form: attribute key(s) managed by Joryio not sent: ' . implode(', ', array_unique($refused)), 'warning');
            }
            $config = Joryio_Forms_Payload::normalize_config(array(
                'enabled' => true,
                'list_id' => isset($settings['joryio_list']) ? $settings['joryio_list'] : '',
                'mode' => isset($settings['joryio_mode']) ? $settings['joryio_mode'] : Joryio_Forms_Payload::MODE_CONSENT,
                'consent_field' => isset($settings['joryio_consent_field']) ? $settings['joryio_consent_field'] : '',
                'mapping' => $mapping,
                'channels' => isset($settings['joryio_channels']) ? $settings['joryio_channels'] : array(),
                // No stored value = the control's default (on, 1.6.43); an existing action left off carries '' (migrate_resubscribe_default).
                'confirm_resubscribe' => !isset($settings['joryio_confirm_resubscribe']) || $settings['joryio_confirm_resubscribe'] === 'yes',
                'signup_subscribe' => isset($settings['joryio_signup_subscribe']) && $settings['joryio_signup_subscribe'] === 'yes',
                'fixed_consent_text' => isset($settings['joryio_fixed_consent_text']) ? $settings['joryio_fixed_consent_text'] : '',
            ));
            // Elementor posts the page the form is on as "referrer".
            $page_url = isset($_POST['referrer']) ? esc_url_raw(wp_unslash($_POST['referrer'])) : (string) wp_get_referer(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Elementor Pro verified its form submission before running this action

            $record_fields = (array) $record->get('fields');
            // The Acceptance field's own text (found by its ID and checked by its TYPE).
            $consent_text = Joryio_Forms_Payload::elementor_consent_text(
                $record_fields,
                isset($settings['form_fields']) && is_array($settings['form_fields']) ? $settings['form_fields'] : array(),
                $config['consent_field']
            );

            $idempotency_key = Joryio_Forms::new_idempotency_key();
            $payload = Joryio_Forms_Payload::build(array(
                'source' => 'elementor',
                'form_id' => isset($settings['id']) ? $settings['id'] : '',
                'form_name' => isset($settings['form_name']) ? $settings['form_name'] : '',
                'page_url' => $page_url,
                'values' => Joryio_Forms_Payload::elementor_values($record_fields),
                'config' => $config,
                'idempotency_key' => $idempotency_key,
                'submitted_at' => gmdate('c'),
                'consent_text' => $consent_text,
                'shopper_ip' => Joryio_Consent_Limiter::shopper_ip(),
                // 1.6.34: a signed-in customer may update their phone (D337).
                'customer_proof' => Joryio_Forms::submitter_proof($idempotency_key),
            ));
            if ($payload === null) {
                joryio()->log('Elementor form: no mapped email or phone in the submission, nothing sent', 'warning');
                return;
            }
            Joryio_Forms::enqueue($payload);
            // 1.6.41: a signup form with no consent text subscribes nobody - say so.
            $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Elementor Pro verified its form submission before running this action
            $form_id = isset($settings['id']) ? Joryio_Forms_Payload::sanitize_field_id($settings['id']) : '';
            Joryio_Forms::check_signup_text_gap('elementor:' . $post_id . ':' . $form_id, $config, array(
                'source' => 'elementor',
                'form_id' => $form_id,
                'form_name' => isset($settings['form_name']) && is_scalar($settings['form_name']) ? sanitize_text_field((string) $settings['form_name']) : '',
                'post_id' => $post_id,
            ));
        } catch (\Throwable $e) {
            // The visitor's submission must succeed whatever happens here.
            joryio()->log('Elementor form hand-off failed: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * Exported templates carry no workspace list ids or field mapping.
     *
     * @param array $element
     * @return array
     */
    public function on_export($element) {
        foreach (self::CONTROLS as $control) {
            unset($element['settings'][$control]);
        }
        return $element;
    }
}
