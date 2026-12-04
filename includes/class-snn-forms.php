<?php
/**
 * Registration forms: storage, front-end rendering, submission handling and
 * the approval logic that decides whether a submission becomes a ticket.
 */

if (!defined('ABSPATH')) exit;

class SNN_T_Forms {

    const NONCE = 'snn_ticket_form_submit';

    /** Minimum seconds between a form rendering and a genuine submission. */
    const MIN_FILL_SECONDS = 3;

    /** Set while handling a submission made with fetch() rather than a page post. */
    private static $ajax = false;
    private static $current_form = null;

    public static function init() {
        add_shortcode('snn_ticket_form', [__CLASS__, 'shortcode']);
        add_action('admin_post_snn_ticket_form_submit',        [__CLASS__, 'handle_submit']);
        add_action('admin_post_nopriv_snn_ticket_form_submit', [__CLASS__, 'handle_submit']);
    }

    /* ------------------------------------------------------------------
     * Model
     * ---------------------------------------------------------------- */

    public static function field_types() {
        return [
            'text'     => __('Short answer', 'snn-tickets'),
            'textarea' => __('Long answer', 'snn-tickets'),
            'select'   => __('Dropdown', 'snn-tickets'),
            'radio'    => __('Pick one', 'snn-tickets'),
            'checkbox' => __('Pick several', 'snn-tickets'),
            'consent'  => __('"I agree" box', 'snn-tickets'),
            'email'    => __('Email address', 'snn-tickets'),
            'tel'      => __('Phone number', 'snn-tickets'),
            'number'   => __('Number', 'snn-tickets'),
            'date'     => __('Date', 'snn-tickets'),
            'hidden'   => __('Hidden value', 'snn-tickets'),
            // A line that splits the form. It asks nothing, so it has no answer.
            'divider'  => __('Divider', 'snn-tickets'),
            // Any HTML and CSS, shown as written between the questions. It asks nothing.
            'html'     => __('HTML block', 'snn-tickets'),
        ];
    }

    /** Rule operators, worded to read as a sentence: "Company is Acme". */
    public static function operators() {
        return [
            'equals'       => __('is', 'snn-tickets'),
            'not_equals'   => __('is not', 'snn-tickets'),
            'contains'     => __('contains', 'snn-tickets'),
            'starts_with'  => __('starts with', 'snn-tickets'),
            'ends_with'    => __('ends with', 'snn-tickets'),
            'in_list'      => __('is one of', 'snn-tickets'),
            'email_domain' => __('email domain is', 'snn-tickets'),
            'not_empty'    => __('is filled in', 'snn-tickets'),
            'is_empty'     => __('is empty', 'snn-tickets'),
            'checked'      => __('is ticked', 'snn-tickets'),
            'not_checked'  => __('is not ticked', 'snn-tickets'),
        ];
    }

    /** Operators that compare against nothing. */
    public static function valueless_operators() {
        return ['not_empty', 'is_empty', 'checked', 'not_checked'];
    }

    public static function default_settings() {
        return [
            'approval_mode'         => 'auto',
            'rules'                 => [],
            'rules_match'           => 'all',
            'rules_fallback'        => 'manual',
            'max_tickets'           => 0,
            'one_per_email'         => 1,
            'send_confirmation'     => 1,
            'send_rejection'        => 0,
            'template_confirmation' => '',
            'template_ticket'       => '',
            'template_rejection'    => '',
            // Per-form wording. Blank falls back to the selected template,
            // then to the built-in default.
            'confirmation_subject'  => '',
            'confirmation_body'     => '',
            'ticket_subject'        => '',
            'ticket_body'           => '',
            'notify_admin'          => 1,
            'notify_email'          => '',
            'submit_label'          => __('Get my ticket', 'snn-tickets'),
            'success_message'       => __("You're in! Your ticket is on its way to your inbox.", 'snn-tickets'),
            'pending_message'       => __("Thanks! We'll review your request and email you soon.", 'snn-tickets'),
            'full_message'          => __('Sorry, this event is fully booked.', 'snn-tickets'),
            'duplicate_message'     => __("You've already signed up with this email address.", 'snn-tickets'),
            'error_message'         => __('Something went wrong. Please try again.', 'snn-tickets'),
            'code_invalid_message'  => __('This link is not valid. Please check it, or ask for a new one.', 'snn-tickets'),
            'invites_used_message'  => __('All invites for this link have been used.', 'snn-tickets'),
            // A sign-up with more people on it than there are places or invites left.
            'group_short_message'   => __('There are not enough places left for everyone on this sign-up. Try again with fewer people.', 'snn-tickets'),
            'redirect_url'          => '',
            'accent_color'          => '',
            'show_remaining'        => 0,
            // Needs the Sell Placement plugin: sign-ups must carry a code from its link.
            'require_placement_code' => 0,
            // How many people one code allows. Each person uses one invite.
            'invites_per_code'       => 2,
            // Sell Placement products whose codes get this form's invites (see SNN_T_Placements::invites_for).
            'placement_products'     => [],
        ];
    }

    public static function default_fields() {
        return [
            [
                'key'         => 'name',
                'type'        => 'text',
                'label'       => __('Full name', 'snn-tickets'),
                'placeholder' => '',
                'required'    => 1,
                'options'     => [],
                'map_to'      => 'name',
            ],
            [
                'key'         => 'email',
                'type'        => 'email',
                'label'       => __('Email address', 'snn-tickets'),
                'placeholder' => '',
                'required'    => 1,
                'options'     => [],
                'map_to'      => 'email',
            ],
        ];
    }

    public static function get($id) {
        global $wpdb;
        $table = SNN_T_DB::forms();
        $form  = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", (int)$id));
        return $form ? self::hydrate($form) : null;
    }

    public static function all() {
        global $wpdb;
        $table = SNN_T_DB::forms();
        $rows  = $wpdb->get_results("SELECT * FROM {$table} ORDER BY id DESC");
        return array_map([__CLASS__, 'hydrate'], $rows);
    }

    /** The sign-up form of an event: the first one, if several exist. */
    public static function for_list($list_id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . SNN_T_DB::forms() . " WHERE list_id = %d ORDER BY id ASC LIMIT 1", (int)$list_id));
        return $row ? self::hydrate($row) : null;
    }

    public static function all_for_list($list_id) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . SNN_T_DB::forms() . " WHERE list_id = %d ORDER BY id ASC", (int)$list_id));
        return array_map([__CLASS__, 'hydrate'], (array)$rows);
    }

    private static function hydrate($form) {
        $fields   = json_decode((string)$form->fields, true);
        $settings = json_decode((string)$form->settings, true);

        $form->fields   = is_array($fields) ? $fields : self::default_fields();
        $form->settings = array_merge(self::default_settings(), is_array($settings) ? $settings : []);

        return $form;
    }

    public static function save($id, $data) {
        global $wpdb;
        $table = SNN_T_DB::forms();
        $now   = current_time('mysql');

        $row = [
            'name'       => sanitize_text_field($data['name'] ?? 'Untitled form'),
            'list_id'    => (int)($data['list_id'] ?? 0),
            'status'     => in_array($data['status'] ?? '', ['active', 'closed'], true) ? $data['status'] : 'active',
            'fields'     => wp_json_encode(self::sanitize_fields($data['fields'] ?? [])),
            'settings'   => wp_json_encode(self::sanitize_settings($data['settings'] ?? [])),
            'updated_at' => $now,
        ];
        $formats = ['%s', '%d', '%s', '%s', '%s', '%s'];

        if ($id) {
            $wpdb->update($table, $row, ['id' => (int)$id], $formats, ['%d']);
            return (int)$id;
        }

        $row['created_at'] = $now;
        $formats[] = '%s';
        $wpdb->insert($table, $row, $formats);
        return (int)$wpdb->insert_id;
    }

    public static function delete($id) {
        global $wpdb;
        $wpdb->delete(SNN_T_DB::forms(), ['id' => (int)$id], ['%d']);
    }

    public static function sanitize_fields($fields) {
        $out  = [];
        $seen = [];
        $types = self::field_types();

        foreach ((array)$fields as $f) {
            $type  = isset($types[$f['type'] ?? '']) ? $f['type'] : 'text';
            // The "I agree" text may carry a link, such as the privacy policy. Other labels are plain text.
            $label = $type === 'consent'
                ? trim(wp_kses_post((string)($f['label'] ?? '')))
                : sanitize_text_field($f['label'] ?? '');
            // Dividers and HTML blocks ask nothing, so they need no label.
            $block = in_array($type, ['divider', 'html'], true);
            if ($label === '' && !$block) continue;

            $key = sanitize_key($f['key'] ?? '');
            if ($key === '') {
                $key = sanitize_key(sanitize_title($label));
            }
            if ($key === '') $key = $block ? $type : 'field';
            // Keys address fields in rules and {field:key} tags, so they
            // have to stay unique.
            $base = $key; $n = 2;
            while (isset($seen[$key])) { $key = $base . '_' . $n; $n++; }
            $seen[$key] = true;

            $options = [];
            foreach ((array)($f['options'] ?? []) as $opt) {
                $opt = sanitize_text_field($opt);
                if ($opt !== '') $options[] = $opt;
            }

            $map_to = in_array($f['map_to'] ?? '', ['name', 'email'], true) ? $f['map_to'] : '';
            // A name is typed as text and a ticket address as an email field, so the answer is always the right kind.
            if (($map_to === 'name' && $type !== 'text') || ($map_to === 'email' && $type !== 'email')) $map_to = '';

            $row = [
                'key'         => $key,
                'type'        => $type,
                'label'       => $label,
                'placeholder' => sanitize_text_field($f['placeholder'] ?? ''),
                'required'    => !empty($f['required']) ? 1 : 0,
                'options'     => $options,
                'map_to'      => $map_to,
                'default'     => sanitize_text_field($f['default'] ?? ''),
            ];
            if ($type === 'divider') {
                $row['required'] = 0;
                $color = strtolower(trim((string)($f['color'] ?? '')));
                $row['color']  = preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '#c3c4c7';
                $row['height'] = max(1, min(20, (int)($f['height'] ?? 1)));
            }
            if ($type === 'html') {
                $row['required'] = 0;
                // The admin's HTML and CSS is kept as written. Someone without permission to post
                // unfiltered HTML gets the usual cleaning.
                $html = is_string($f['html'] ?? null) ? $f['html'] : '';
                $row['html'] = current_user_can('unfiltered_html') ? $html : wp_kses_post($html);
            }
            $out[] = $row;
        }

        // The first address is the buyer's. Tickets must reach someone, so it is always required.
        foreach ($out as $i => $row) {
            if ($row['map_to'] === 'email') {
                $out[$i]['required'] = 1;
                break;
            }
        }

        return $out;
    }

    public static function sanitize_settings($settings) {
        $d   = self::default_settings();
        $s   = is_array($settings) ? $settings : [];
        $out = $d;

        $out['approval_mode']  = in_array($s['approval_mode'] ?? '', ['auto', 'manual', 'conditional'], true) ? $s['approval_mode'] : 'auto';
        $out['rules_match']    = in_array($s['rules_match'] ?? '', ['any', 'all'], true) ? $s['rules_match'] : 'all';
        $out['rules_fallback'] = in_array($s['rules_fallback'] ?? '', ['manual', 'reject'], true) ? $s['rules_fallback'] : 'manual';

        $ops = self::operators();
        $rules = [];
        foreach ((array)($s['rules'] ?? []) as $r) {
            $field = sanitize_key($r['field'] ?? '');
            $op    = isset($ops[$r['op'] ?? '']) ? $r['op'] : 'equals';
            if ($field === '') continue;
            $rules[] = [
                'field' => $field,
                'op'    => $op,
                'value' => sanitize_text_field($r['value'] ?? ''),
            ];
        }
        $out['rules'] = $rules;

        $out['max_tickets']   = max(0, (int)($s['max_tickets'] ?? 0));
        $out['one_per_email'] = !empty($s['one_per_email']) ? 1 : 0;

        foreach (['send_confirmation', 'send_rejection', 'notify_admin'] as $k) {
            $out[$k] = !empty($s[$k]) ? 1 : 0;
        }
        foreach (['template_confirmation', 'template_ticket', 'template_rejection'] as $k) {
            $out[$k] = sanitize_text_field($s[$k] ?? '');
        }
        foreach (['confirmation_subject', 'ticket_subject'] as $k) {
            $out[$k] = sanitize_text_field($s[$k] ?? '');
        }
        // Bodies are HTML emails the admin writes, so keep the markup that
        // post content is allowed to carry.
        foreach (['confirmation_body', 'ticket_body'] as $k) {
            $out[$k] = trim(wp_kses_post((string)($s[$k] ?? '')));
        }

        $notify = sanitize_email($s['notify_email'] ?? '');
        $out['notify_email'] = ($notify && is_email($notify)) ? $notify : '';

        foreach (['submit_label', 'success_message', 'pending_message', 'full_message',
                  'duplicate_message', 'error_message', 'code_invalid_message', 'invites_used_message', 'group_short_message'] as $k) {
            $val = sanitize_text_field($s[$k] ?? '');
            $out[$k] = $val !== '' ? $val : $d[$k];
        }

        $redirect = esc_url_raw($s['redirect_url'] ?? '');
        $out['redirect_url'] = $redirect;

        $accent = trim((string)($s['accent_color'] ?? ''));
        $out['accent_color']   = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : '';
        $out['show_remaining'] = !empty($s['show_remaining']) ? 1 : 0;
        $out['require_placement_code'] = !empty($s['require_placement_code']) ? 1 : 0;
        // An empty count means the default; anything else is kept between 1 and 10.
        $invites = isset($s['invites_per_code']) && $s['invites_per_code'] !== '' ? (int)$s['invites_per_code'] : $d['invites_per_code'];
        $out['invites_per_code'] = max(1, min(10, $invites));
        // Products whose placement codes use this form's "Invites per code" in order links.
        $out['placement_products'] = array_values(array_unique(array_filter(array_map('intval', (array)($s['placement_products'] ?? [])))));

        return $out;
    }

    /* ------------------------------------------------------------------
     * Approval logic
     * ---------------------------------------------------------------- */

    /**
     * Evaluate one rule against submitted data.
     */
    public static function rule_matches($rule, $data) {
        $raw = $data[$rule['field']] ?? '';
        $value = is_array($raw) ? implode(', ', $raw) : (string)$raw;
        $target = (string)($rule['value'] ?? '');

        switch ($rule['op']) {
            case 'equals':
                return strcasecmp(trim($value), trim($target)) === 0;
            case 'not_equals':
                return strcasecmp(trim($value), trim($target)) !== 0;
            case 'contains':
                return $target !== '' && stripos($value, $target) !== false;
            case 'starts_with':
                return $target !== '' && stripos($value, $target) === 0;
            case 'ends_with':
                $t = trim($target);
                return $t !== '' && strcasecmp(substr(trim($value), -strlen($t)), $t) === 0;
            case 'is_empty':
                return trim($value) === '';
            case 'not_empty':
                return trim($value) !== '';
            case 'checked':
                return !empty($raw);
            case 'not_checked':
                return empty($raw);
            case 'email_domain':
                $domain = strtolower(substr(strrchr($value, '@') ?: '', 1));
                return $domain !== '' && $domain === strtolower(trim($target));
            case 'in_list':
                $list = array_filter(array_map('trim', explode(',', $target)));
                foreach ($list as $candidate) {
                    if (strcasecmp(trim($value), $candidate) === 0) return true;
                }
                return false;
        }

        return false;
    }

    /**
     * Decide what happens to a submission.
     *
     * @return string 'approved'|'pending'|'rejected'
     */
    public static function decide($form, $data) {
        $mode = $form->settings['approval_mode'];

        if ($mode === 'auto')   return 'approved';
        if ($mode === 'manual') return 'pending';

        // conditional
        $rules = $form->settings['rules'];
        if (empty($rules)) {
            return $form->settings['rules_fallback'] === 'reject' ? 'rejected' : 'pending';
        }

        $matched = 0;
        foreach ($rules as $rule) {
            if (self::rule_matches($rule, $data)) $matched++;
        }

        $passes = $form->settings['rules_match'] === 'any'
            ? $matched > 0
            : $matched === count($rules);

        if ($passes) return 'approved';

        return $form->settings['rules_fallback'] === 'reject' ? 'rejected' : 'pending';
    }

    /* ------------------------------------------------------------------
     * Front end
     * ---------------------------------------------------------------- */

    public static function shortcode($atts) {
        $atts = shortcode_atts(['id' => 0], $atts, 'snn_ticket_form');
        $form = self::get((int)$atts['id']);

        if (!$form) {
            return current_user_can(SNN_T_Tickets::cap())
                ? '<p><strong>SNN Tickets:</strong> no form with id ' . (int)$atts['id'] . '.</p>'
                : '';
        }

        ob_start();
        self::render_form($form);
        return ob_get_clean();
    }

    private static function is_full($form) {
        $max = (int)$form->settings['max_tickets'];
        if ($max <= 0) return false;
        return self::issued_count($form) >= $max;
    }

    /**
     * Places taken in the form's event: active tickets plus people still
     * waiting for a decision, however they arrived.
     */
    public static function issued_count($form) {
        return SNN_T_Events::spots_taken((int)$form->list_id);
    }

    public static function messages($form) {
        return [
            'approved'  => ['ok',   $form->settings['success_message']],
            'pending'   => ['ok',   $form->settings['pending_message']],
            // A rejection is not announced on screen; the email (if enabled)
            // does that more gently.
            'rejected'  => ['ok',   $form->settings['pending_message']],
            'full'      => ['warn', $form->settings['full_message']],
            'duplicate' => ['warn', $form->settings['duplicate_message']],
            'error'     => ['err',  $form->settings['error_message']],
            'code_invalid' => ['err', $form->settings['code_invalid_message']],
            'code_used'    => ['err', $form->settings['invites_used_message']],
            'short'        => ['err', $form->settings['group_short_message']],
        ];
    }

    private static function render_form($form) {
        $result = isset($_GET['snn_result']) ? sanitize_key(wp_unslash($_GET['snn_result'])) : '';
        $for_id = isset($_GET['snn_form']) ? (int)$_GET['snn_form'] : 0;
        $errors = [];
        $old    = [];

        if (!empty($_GET['snn_err']) && $for_id === (int)$form->id) {
            $stash = get_transient('snn_t_err_' . sanitize_key(wp_unslash($_GET['snn_err'])));
            if (is_array($stash)) {
                $errors = $stash['errors'] ?? [];
                $old    = $stash['values'] ?? [];
            }
        }

        $accent = $form->settings['accent_color'] ?: '#111111';
        echo '<div class="snn-ticket-form-wrap snn-form-id-' . (int)$form->id . '" id="snn-form-' . (int)$form->id . '" style="--snn-accent:' . esc_attr($accent) . '">';
        self::render_styles();

        if ($for_id === (int)$form->id && $result) {
            $messages = self::messages($form);
            if (isset($messages[$result])) {
                list($kind, $text) = $messages[$result];
                echo '<div class="snn-form-notice snn-' . esc_attr($kind) . '" role="status" tabindex="-1">' . esc_html($text) . '</div>';
                if (in_array($result, ['approved', 'pending', 'rejected'], true)) {
                    echo '</div>';
                    return; // form done, do not re-render the fields
                }
            }
        }

        if ($form->status === 'closed' || self::is_full($form)) {
            echo '<div class="snn-form-notice snn-warn">' . esc_html($form->settings['full_message']) . '</div></div>';
            return;
        }

        // The code comes from the link (?code=...). Without a usable one there is no form.
        $code = '';
        if (!empty($form->settings['require_placement_code'])) {
            $invites = (int)$form->settings['invites_per_code'];
            $link    = self::placement_link($_GET);
            $pool    = SNN_T_Placements::pool($link['code'], $link['order_id'], $link['type']);
            $state   = SNN_T_Placements::check_pool($pool, $invites);
            $code    = $pool ? $pool[0] : '';
            if ($state !== 'ok') {
                // A refused sign-up comes back with its message already shown above.
                if (!in_array($result, ['code_invalid', 'code_used'], true)) {
                    $text = $state === 'used' ? $form->settings['invites_used_message'] : $form->settings['code_invalid_message'];
                    echo '<div class="snn-form-notice snn-err" role="status">' . esc_html($text) . '</div>';
                }
                echo '</div>';
                return;
            }
        }

        // With a code, its invites replace the event's spot count.
        $left = 0;
        if ($code !== '') {
            $left = SNN_T_Placements::left_pool($pool, $invites);
            echo '<p class="snn-form-remaining">' . esc_html(sprintf(_n('%d ticket left', '%d tickets left', $left, 'snn-tickets'), $left)) . '</p>';
        } elseif (!empty($form->settings['show_remaining']) && (int)$form->settings['max_tickets'] > 0) {
            $left = max(0, (int)$form->settings['max_tickets'] - self::issued_count($form));
            echo '<p class="snn-form-remaining">' . esc_html(sprintf(_n('%d spot left', '%d spots left', $left, 'snn-tickets'), $left)) . '</p>';
        }

        // Errors not tied to a field go on top; the rest sit under their field.
        $field_keys = array_column($form->fields, 'key');
        $general = array_filter($errors, function ($k) use ($field_keys) { return !in_array($k, $field_keys, true); }, ARRAY_FILTER_USE_KEY);
        echo '<div class="snn-form-notice snn-err" data-snn-errors role="alert"' . ($general ? '' : ' hidden') . '>';
        if ($general) {
            echo '<ul class="snn-form-errors">';
            foreach ($general as $e) echo '<li class="snn-form-error">' . esc_html($e) . '</li>';
            echo '</ul>';
        }
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="snn-ticket-form snn-ticket-form-' . (int)$form->id . '" novalidate data-snn-form>';
        echo '<input type="hidden" name="action" value="snn_ticket_form_submit">';
        echo '<input type="hidden" name="form_id" value="' . (int)$form->id . '">';
        echo '<input type="hidden" name="redirect_to" value="' . esc_attr(self::current_url()) . '">';
        echo '<input type="hidden" name="snn_t" value="' . esc_attr(time()) . '">';
        if ($code !== '') {
            echo '<input type="hidden" name="snn_placement_code" value="' . esc_attr($link['code']) . '">';
            if ($link['order_id']) {
                echo '<input type="hidden" name="snn_order_id" value="' . (int)$link['order_id'] . '">';
                echo '<input type="hidden" name="snn_placement_type" value="' . esc_attr($link['type']) . '">';
            }
        }
        wp_nonce_field(self::NONCE, 'snn_nonce');

        // Honeypot: a real person never fills this in.
        echo '<div class="snn-hp" aria-hidden="true">'
           . '<label>Leave this field empty<input type="text" name="snn_website" tabindex="-1" autocomplete="off"></label>'
           . '</div>';

        // A code with more than one invite left lets the visitor add people, up to what is left.
        // People sent back after an error without JavaScript are shown again.
        $max_people = $code !== '' ? $left : 1;
        $shown      = $max_people > 1 ? min($max_people, self::posted_people($form, (array)$old)) : 1;
        $after      = self::person_anchor($form);

        // Only the first name and address are the buyer's, so the browser's autofill is left out of the rest.
        $seen = [];
        foreach ($form->fields as $field) {
            $role = $field['map_to'] ?? '';
            if ($role !== '' && isset($seen[$role])) $field['autofill'] = false;
            $seen[$role] = true;
            self::render_field($field, $old[$field['key']] ?? null, $errors[$field['key']] ?? '');

            if ($max_people > 1 && $field['key'] === $after) {
                echo '<div class="snn-people" data-snn-people data-max="' . (int)$max_people . '">';
                for ($n = 2; $n <= $shown; $n++) self::render_person($form, $n, (array)$old, $errors);
                echo '</div>';
                echo '<template data-snn-person-tpl>';
                self::render_person($form, '__N__', [], []);
                echo '</template>';
                echo '<p class="snn-people-actions">'
                   . '<button type="button" class="snn-add-person" data-snn-add' . ($shown >= $max_people ? ' hidden' : '') . '>+ ' . esc_html__('Add person', 'snn-tickets') . '</button> '
                   . '<button type="button" class="snn-remove-person" data-snn-remove' . ($shown < 2 ? ' hidden' : '') . '>' . esc_html__('Remove last person', 'snn-tickets') . '</button>'
                   . '</p>';
            }
        }

        echo '<p class="snn-form-submit"><button type="submit" class="snn-submit-button">'
           . esc_html($form->settings['submit_label']) . '</button></p>';
        echo '</form></div>';

        self::render_script();
    }

    /**
     * @param string $prefix input name to nest the answer under, e.g.
     *                       "snn_att[2]" for the third attendee in the shop
     */
    public static function render_field($field, $old = null, $error = '', $prefix = 'snn_field') {
        $id       = 'snn-f-' . ($prefix !== 'snn_field' ? trim(preg_replace('/[^A-Za-z0-9_]+/', '-', $prefix), '-') . '-' : '') . esc_attr($field['key']);
        $name     = esc_attr($prefix) . '[' . esc_attr($field['key']) . ']';
        $required = !empty($field['required']);
        $value    = $old !== null ? $old : ($field['default'] ?? '');
        $err_id   = $id . '-err';
        $aria     = ' aria-describedby="' . $err_id . '"' . ($error !== '' ? ' aria-invalid="true"' : '');

        if ($field['type'] === 'hidden') {
            echo '<input type="hidden" name="' . $name . '" value="' . esc_attr($value) . '">';
            return;
        }

        if ($field['type'] === 'divider') {
            $color  = preg_match('/^#[0-9a-f]{6}$/', (string)($field['color'] ?? '')) ? $field['color'] : '#c3c4c7';
            $height = max(1, min(20, (int)($field['height'] ?? 1)));
            // A plain separator element rather than an <hr>, which many themes restyle or hide.
            echo '<div class="snn-field-divider" data-key="' . esc_attr($field['key']) . '">'
               . '<div class="snn-divider" role="separator" style="height:0;border:0;border-top:' . $height . 'px solid ' . esc_attr($color) . '"></div></div>';
            return;
        }

        if ($field['type'] === 'html') {
            // The admin's own HTML and CSS, as sanitised when the form was saved.
            echo '<div class="snn-field-html" data-key="' . esc_attr($field['key']) . '">' . ($field['html'] ?? '') . '</div>';
            return;
        }

        echo '<div class="snn-field snn-field-' . esc_attr($field['type'])
           . ' snn-field-key-' . esc_attr($field['key'])
           . ($required ? ' snn-field-required' : '')
           . ($error !== '' ? ' snn-has-error' : '') . '" data-key="' . esc_attr($field['key']) . '">';

        // The "I agree" text may carry a link, so it is printed as allowed HTML; other labels are escaped.
        $label_text = $field['type'] === 'consent' ? wp_kses_post((string)$field['label']) : esc_html($field['label']);
        $label_html = $label_text . ($required ? ' <span class="snn-req" aria-hidden="true">*</span>' : '');

        switch ($field['type']) {
            case 'textarea':
                echo '<label class="snn-field-label" for="' . $id . '">' . $label_html . '</label>';
                echo '<textarea class="snn-input snn-textarea" id="' . $id . '" name="' . $name . '" rows="4"'
                   . ($required ? ' required' : '') . $aria
                   . ' placeholder="' . esc_attr($field['placeholder']) . '">' . esc_textarea((string)$value) . '</textarea>';
                break;

            case 'select':
                echo '<label class="snn-field-label" for="' . $id . '">' . $label_html . '</label>';
                echo '<select class="snn-input snn-select" id="' . $id . '" name="' . $name . '"' . ($required ? ' required' : '') . $aria . '>';
                echo '<option class="snn-option snn-option-empty" value="">' . esc_html($field['placeholder'] ?: __('Choose…', 'snn-tickets')) . '</option>';
                foreach ($field['options'] as $opt) {
                    echo '<option class="snn-option" value="' . esc_attr($opt) . '"' . selected($value, $opt, false) . '>'
                       . esc_html($opt) . '</option>';
                }
                echo '</select>';
                break;

            case 'radio':
            case 'checkbox':
                $multi = $field['type'] === 'checkbox';
                $selected = $multi ? (is_array($value) ? $value : []) : [$value];
                echo '<fieldset class="snn-fieldset"' . $aria . '><legend class="snn-label">' . $label_html . '</legend>';
                echo '<span class="snn-choices snn-choices-' . esc_attr($field['type']) . '">';
                foreach ($field['options'] as $i => $opt) {
                    $oid = $id . '-' . $i;
                    echo '<label class="snn-choice snn-choice-' . esc_attr($field['type']) . '" for="' . $oid . '">'
                       . '<input class="snn-input snn-' . esc_attr($field['type']) . '" type="' . esc_attr($field['type']) . '" id="' . $oid
                       . '" name="' . $name . ($multi ? '[]' : '') . '" value="' . esc_attr($opt) . '"'
                       . (in_array($opt, $selected, true) ? ' checked' : '') . (!$multi && $required ? ' required' : '') . '> '
                       . '<span class="snn-choice-text">' . esc_html($opt) . '</span></label>';
                }
                echo '</span></fieldset>';
                break;

            case 'consent':
                echo '<label class="snn-choice snn-choice-consent snn-consent" for="' . $id . '">'
                   . '<input class="snn-input snn-checkbox snn-consent-input" type="checkbox" id="' . $id . '" name="' . $name . '" value="1"'
                   . checked((string)$value, '1', false) . ($required ? ' required' : '') . $aria . '> '
                   . '<span>' . $label_html . '</span></label>';
                break;

            default: // text, email, tel, number, date
                $auto = ['email' => 'email', 'tel' => 'tel'][$field['type']] ?? ($field['map_to'] === 'name' ? 'name' : '');
                if (isset($field['autofill']) && $field['autofill'] === false) $auto = '';
                echo '<label class="snn-field-label" for="' . $id . '">' . $label_html . '</label>';
                echo '<input class="snn-input snn-input-' . esc_attr($field['type']) . '"'
                   . ' type="' . esc_attr($field['type']) . '" id="' . $id . '" name="' . $name . '"'
                   . ' value="' . esc_attr(is_array($value) ? '' : (string)$value) . '"'
                   . ' placeholder="' . esc_attr($field['placeholder']) . '"'
                   . ($required ? ' required' : '') . $aria
                   . ($auto ? ' autocomplete="' . $auto . '"' : '')
                   . '>';
        }

        echo '<span class="snn-field-error" id="' . $err_id . '"' . ($error !== '' ? '' : ' hidden') . '>' . esc_html($error) . '</span>';
        echo '</div>';
    }

    public static function render_styles() {
        static $done = false;
        if ($done) return;
        $done = true;
        ?>
        <style>
        .snn-ticket-form-wrap{max-width:560px;--snn-accent:#111}
        .snn-ticket-form .snn-field{margin-bottom:10px}
        .snn-ticket-form label,.snn-ticket-form .snn-label{display:block;font-weight:600;line-height:1.3;margin-bottom:4px}
        .snn-ticket-form .snn-fieldset{border:0;padding:0;margin:0}
        .snn-ticket-form .snn-fieldset legend{padding:0}
        .snn-ticket-form input[type=text],.snn-ticket-form input[type=email],
        .snn-ticket-form input[type=tel],.snn-ticket-form input[type=number],
        .snn-ticket-form input[type=date],.snn-ticket-form textarea,
        .snn-ticket-form select{width:100%;padding:8px 10px;border:1px solid #c3c4c7;border-radius:6px;
            font:inherit;background:#fff;color:inherit;box-sizing:border-box}
        /* One-line boxes are a fixed 32px tall, whatever line height the theme sets. Text areas keep growing. */
        .snn-ticket-form input[type=text],.snn-ticket-form input[type=email],
        .snn-ticket-form input[type=tel],.snn-ticket-form input[type=number],
        .snn-ticket-form input[type=date],.snn-ticket-form select{height:32px;padding:0 10px;line-height:normal}
        .snn-ticket-form input:focus,.snn-ticket-form textarea:focus,.snn-ticket-form select:focus{outline:2px solid var(--snn-accent);outline-offset:1px;border-color:var(--snn-accent)}
        .snn-ticket-form textarea{resize:vertical}
        .snn-ticket-form .snn-choices{display:block}
        .snn-ticket-form .snn-choice{display:flex;gap:8px;align-items:flex-start;font-weight:400;margin:0 0 4px}
        .snn-ticket-form .snn-choice input{margin:.25em 0 0;accent-color:var(--snn-accent)}
        .snn-ticket-form .snn-req{color:#b3261e}
        .snn-ticket-form .snn-has-error input,.snn-ticket-form .snn-has-error textarea,.snn-ticket-form .snn-has-error select{border-color:#b3261e}
        .snn-ticket-form .snn-field-error{display:block;color:#b3261e;font-size:.875em;margin-top:4px}
        .snn-ticket-form .snn-field-error[hidden]{display:none}
        .snn-ticket-form .snn-form-submit button{padding:12px 24px;border:0;border-radius:6px;
            background:var(--snn-accent);color:#fff;font:inherit;font-weight:600;cursor:pointer}
        .snn-ticket-form .snn-form-submit button:hover{filter:brightness(1.15)}
        .snn-ticket-form .snn-field-divider{margin:10px 0}
        .snn-ticket-form .snn-divider{width:100%;height:0;margin:0}
        .snn-ticket-form .snn-person-line{border-top:1px solid #c3c4c7;margin:14px 0 10px}
        .snn-ticket-form .snn-people-actions{display:flex;gap:8px;flex-wrap:wrap;margin:4px 0 14px}
        .snn-ticket-form .snn-people-actions button[hidden]{display:none}
        .snn-ticket-form .snn-form-submit button[disabled]{opacity:.6;cursor:progress}
        .snn-hp{position:absolute!important;left:-9999px!important;height:1px;overflow:hidden}
        .snn-form-remaining{font-weight:600;color:var(--snn-accent)}
        .snn-form-notice{padding:12px 14px;border-radius:6px;margin-bottom:16px;border-left:4px solid}
        .snn-form-notice[hidden]{display:none}
        .snn-form-notice ul{margin:0;padding-left:18px}
        .snn-form-notice.snn-ok{background:#edf7ed;border-color:#0a7d32}
        .snn-form-notice.snn-warn{background:#fff8e5;border-color:#dba617}
        .snn-form-notice.snn-err{background:#fcf0f1;border-color:#b3261e}
        </style>
        <?php
    }

    /**
     * Submit with fetch() so the visitor keeps their place and sees errors
     * next to the fields. Without JavaScript the form posts normally.
     */
    private static function render_script() {
        static $done = false;
        if ($done) return;
        $done = true;
        ob_start();
        ?>
        (function(){
            function init(form){
                if (form.dataset.snnReady) return;
                form.dataset.snnReady = '1';
                var wrap = form.closest('.snn-ticket-form-wrap');
                var box = wrap.querySelector('[data-snn-errors]');
                var btn = form.querySelector('.snn-submit-button');

                function clear(){
                    box.hidden = true; box.innerHTML = '';
                    form.querySelectorAll('.snn-has-error').forEach(function(f){ f.classList.remove('snn-has-error'); });
                    form.querySelectorAll('.snn-field-error').forEach(function(e){ e.hidden = true; e.textContent = ''; });
                    form.querySelectorAll('[aria-invalid]').forEach(function(e){ e.removeAttribute('aria-invalid'); });
                }
                function fieldError(key, msg){
                    var f = form.querySelector('.snn-field[data-key="' + key + '"]');
                    if (!f) return false;
                    f.classList.add('snn-has-error');
                    var e = f.querySelector('.snn-field-error');
                    e.textContent = msg; e.hidden = false;
                    var input = f.querySelector('input,select,textarea');
                    if (input) input.setAttribute('aria-invalid', 'true');
                    return true;
                }
                function done(kind, text){
                    wrap.innerHTML = '';
                    var n = document.createElement('div');
                    n.className = 'snn-form-notice snn-' + kind;
                    n.setAttribute('role', 'status'); n.tabIndex = -1;
                    n.textContent = text;
                    wrap.appendChild(n);
                    n.focus();
                }

                // "+ Add person": copies the name and address fields, up to the invites left.
                var people = form.querySelector('[data-snn-people]');
                if (people) {
                    var tpl = form.querySelector('[data-snn-person-tpl]');
                    var add = form.querySelector('[data-snn-add]');
                    var rem = form.querySelector('[data-snn-remove]');
                    var max = parseInt(people.getAttribute('data-max'), 10) || 1;
                    function count(){ return people.querySelectorAll('.snn-person').length + 1; }
                    function sync(){ add.hidden = count() >= max; rem.hidden = count() < 2; }
                    add.addEventListener('click', function(){
                        if (count() >= max) return;
                        var holder = document.createElement('div');
                        holder.innerHTML = tpl.innerHTML.split('__N__').join(String(count() + 1));
                        var p = holder.firstElementChild;
                        people.appendChild(p);
                        sync();
                        var i = p.querySelector('input');
                        if (i) i.focus();
                    });
                    rem.addEventListener('click', function(){
                        var all = people.querySelectorAll('.snn-person');
                        if (all.length) all[all.length - 1].remove();
                        sync();
                        add.focus();
                    });
                    sync();
                }

                form.addEventListener('submit', function(e){
                    if (!window.fetch || !window.FormData) return;
                    e.preventDefault();
                    clear();
                    btn.disabled = true;
                    var fd = new FormData(form);
                    fd.append('snn_ajax', '1');
                    // form.action would return the hidden input named "action".
                    fetch(form.getAttribute('action'), {method:'POST', body:fd, credentials:'same-origin'})
                        .then(function(r){ return r.json(); })
                        .then(function(j){
                            var d = (j && j.data) || {};
                            if (d.redirect) { location.href = d.redirect; return; }
                            if (d.errors) {
                                var general = [], first = null;
                                Object.keys(d.errors).forEach(function(k){
                                    if (!fieldError(k, d.errors[k])) general.push(d.errors[k]);
                                    else if (!first) first = k;
                                });
                                if (general.length) {
                                    var ul = document.createElement('ul');
                                    general.forEach(function(m){ var li = document.createElement('li'); li.textContent = m; ul.appendChild(li); });
                                    box.appendChild(ul);
                                    box.hidden = false;
                                }
                                var sel = first ? '.snn-field[data-key="' + first + '"]' : null;
                                var target = sel ? form.querySelector(sel + ' input,' + sel + ' select,' + sel + ' textarea') : box;
                                if (target) { target.scrollIntoView({block:'center', behavior:'smooth'}); if (target.focus) target.focus({preventScroll:true}); }
                                btn.disabled = false;
                                return;
                            }
                            if (d.final) { done(d.kind || 'ok', d.message || ''); return; }
                            box.textContent = d.message || ''; box.hidden = false;
                            btn.disabled = false;
                        })
                        .catch(function(){ btn.disabled = false; form.submit(); });
                });
            }
            document.querySelectorAll('form[data-snn-form]').forEach(init);
        })();
        <?php
        self::footer_script('snn-tickets-form', ob_get_clean());
    }

    /**
     * Print front-end JavaScript in the footer rather than inside shortcode
     * output: the_content filters (wptexturize) would turn && into &#038;
     * and curl the quotes in an inline <script>.
     */
    public static function footer_script($handle, $js) {
        if (!wp_script_is($handle, 'registered')) {
            wp_register_script($handle, false, [], null, true);
        }
        wp_enqueue_script($handle);
        wp_add_inline_script($handle, $js);
    }

    private static function current_url() {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host   = $_SERVER['HTTP_HOST'] ?? '';
        $uri    = $_SERVER['REQUEST_URI'] ?? '/';
        return esc_url_raw(remove_query_arg(['snn_form', 'snn_result', 'snn_err'], $scheme . $host . $uri));
    }

    /* ------------------------------------------------------------------
     * Submission
     * ---------------------------------------------------------------- */

    public static function handle_submit() {
        self::$ajax = !empty($_POST['snn_ajax']);

        $form_id = isset($_POST['form_id']) ? (int)$_POST['form_id'] : 0;
        $form    = self::get($form_id);
        self::$current_form = $form;

        $redirect = isset($_POST['redirect_to'])
            ? esc_url_raw(wp_unslash($_POST['redirect_to']))
            : home_url('/');

        if (!$form || $form->status === 'closed') {
            self::bounce($redirect, $form_id, $form ? 'full' : 'error');
        }

        if (!isset($_POST['snn_nonce']) || !wp_verify_nonce(wp_unslash($_POST['snn_nonce']), self::NONCE)) {
            self::bounce($redirect, $form_id, 'error');
        }

        // Spam gates: honeypot, minimum fill time, per-IP throttle.
        if (!empty($_POST['snn_website'])) {
            self::bounce($redirect, $form_id, 'error');
        }
        $started = isset($_POST['snn_t']) ? (int)$_POST['snn_t'] : 0;
        if ($started && (time() - $started) < self::MIN_FILL_SECONDS) {
            self::bounce($redirect, $form_id, 'error');
        }
        if (!self::submit_rate_ok()) {
            self::bounce($redirect, $form_id, 'error');
        }

        $raw = isset($_POST['snn_field']) && is_array($_POST['snn_field'])
            ? wp_unslash($_POST['snn_field'])
            : [];

        // Placement code: checked again here, the hidden field is only a convenience.
        $placement_code = '';
        if (!empty($form->settings['require_placement_code'])) {
            $link  = self::placement_link($_POST, 'snn_placement_code', 'snn_order_id', 'snn_placement_type');
            $pool  = SNN_T_Placements::pool($link['code'], $link['order_id'], $link['type']);
            $state = SNN_T_Placements::check_pool($pool, (int)$form->settings['invites_per_code']);
            $placement_code = $pool ? $pool : '';
            if ($state !== 'ok') {
                self::bounce($redirect, $form_id, $state === 'used' ? 'code_used' : 'code_invalid');
            }
        }

        // People added with "+ Add person" (placement codes only) become fields of their own,
        // so they are checked, kept and turned into tickets like the first person.
        if ($placement_code !== '') {
            $added = self::posted_people($form, $raw);
            if ($added > SNN_T_Placements::left_pool($placement_code, (int)$form->settings['invites_per_code'])) {
                self::bounce($redirect, $form_id, 'short');
            }
            if ($added > 1) {
                $form = clone $form;
                $form->fields = self::expand_fields($form, $added);
                self::$current_form = $form;
            }
        }

        list($data, $errors, $name, $email) = self::collect($form, $raw);

        if ($errors) {
            self::bounce_with_errors($redirect, $form_id, $errors, $data);
        }

        // Every person who gets a ticket takes a place, so the sign-up needs room for all of them.
        $holders = self::holders($form, $data, $email);
        $people  = count($holders);

        // Capacity
        if (self::is_full($form)) {
            self::bounce($redirect, $form_id, 'full');
        }
        if (!self::has_room($form, $people)) {
            self::bounce($redirect, $form_id, 'short');
        }

        // One registration per email address: an address already signed up is refused under its own field.
        $taken = self::taken_addresses($form, $data);
        if ($taken) {
            self::bounce_with_errors($redirect, $form_id, $taken, $data);
        }

        $decision = self::decide($form, $data);
        $invites  = (int)$form->settings['invites_per_code'];

        // A code's sign-up claims one of its invites for each person on it. A declined sign-up holds none.
        if ($placement_code !== '' && $decision !== 'rejected') {
            $left = SNN_T_Placements::left_pool($placement_code, $invites);
            if ($left < $people) {
                self::bounce($redirect, $form_id, $left === 0 ? 'code_used' : 'short');
            }
        }

        $ids = self::create_sign_ups($form, $decision, $holders, $data, $placement_code);
        if (!$ids) {
            $left = $placement_code !== '' ? SNN_T_Placements::left_pool($placement_code, $invites) : 0;
            if ($placement_code !== '' && $left === 0) self::bounce($redirect, $form_id, 'code_used');
            if ($placement_code !== '' && $left < $people) self::bounce($redirect, $form_id, 'short');
            self::bounce($redirect, $form_id, 'error');
        }

        // The first record carries the notices for the whole sign-up.
        $first = $ids[0];
        if ($decision === 'approved') {
            $reason = $form->settings['approval_mode'] === 'conditional' ? __('Matched your rules', 'snn-tickets') : '';
            foreach ($ids as $sid) SNN_T_Submissions::approve($sid, 0, $reason);
        } elseif ($decision === 'rejected') {
            foreach ($ids as $sid) SNN_T_Submissions::reject($sid, 0, __('Did not match your rules', 'snn-tickets'));
        } elseif ($email) {
            // Awaiting review: acknowledge receipt now, the tickets come later.
            SNN_T_Mailer::send_event_email('confirmation', (int)$form->list_id, [
                'name'          => $name,
                'email'         => $email,
                'form_name'     => $form->name,
                'fields'        => $data,
                'submission_id' => $first,
            ]);
        }

        self::notify_admin($form, $first, $name, $email, $decision);

        if ($form->settings['redirect_url']) {
            if (self::$ajax) wp_send_json_success(['final' => true, 'redirect' => $form->settings['redirect_url']]);
            wp_safe_redirect($form->settings['redirect_url']);
            exit;
        }

        self::bounce($redirect, $form_id, $decision);
    }

    /**
     * Validate and normalise the posted values.
     *
     * @return array [data, errors keyed by field key, name, email]
     */
    public static function collect($form, $raw) {
        $data   = [];
        $errors = [];
        $name   = '';
        $email  = '';

        foreach ($form->fields as $field) {
            // Dividers and HTML blocks have no answer.
            if (in_array($field['type'], ['divider', 'html'], true)) continue;

            $key = $field['key'];
            $value = $raw[$key] ?? ($field['type'] === 'checkbox' ? [] : '');
            $error = '';

            if ($field['type'] === 'checkbox') {
                $value = array_values(array_filter(array_map('sanitize_text_field', (array)$value)));
                // Only accept values the form actually offers.
                $value = array_values(array_intersect($value, $field['options']));
                $empty = empty($value);
            } elseif ($field['type'] === 'consent') {
                $value = !empty($value) ? '1' : '';
                $empty = $value === '';
            } elseif ($field['type'] === 'textarea') {
                $value = sanitize_textarea_field((string)$value);
                $empty = trim($value) === '';
            } elseif ($field['type'] === 'email') {
                $value = sanitize_email(trim((string)$value));
                $empty = $value === '';
                if (!$empty && !is_email($value)) {
                    $error = sprintf(__('%s does not look like a valid email address.', 'snn-tickets'), $field['label']);
                }
            } else {
                $value = sanitize_text_field((string)$value);
                $empty = trim($value) === '';

                if (in_array($field['type'], ['select', 'radio'], true) && !$empty
                    && !in_array($value, $field['options'], true)) {
                    $error = sprintf(__('%s is not one of the available choices.', 'snn-tickets'), $field['label']);
                }
            }

            if (!empty($field['required']) && $empty) {
                $error = $field['type'] === 'consent'
                    ? __('Please tick this box to continue.', 'snn-tickets')
                    : sprintf(__('%s is required.', 'snn-tickets'), $field['label']);
            }

            if ($error !== '') $errors[$key] = $error;

            $data[$key] = $value;

            if ($field['map_to'] === 'name'  && $name === '')  $name  = is_array($value) ? '' : (string)$value;
            if ($field['map_to'] === 'email' && $email === '') $email = is_array($value) ? '' : (string)$value;
        }

        // Each address can be on a sign-up once: two tickets to one inbox must be two different addresses.
        $seen_addresses = [];
        foreach ($form->fields as $field) {
            $key = $field['key'];
            if (($field['map_to'] ?? '') !== 'email' || isset($errors[$key]) || empty($data[$key])) continue;
            $address = strtolower((string)$data[$key]);
            if (isset($seen_addresses[$address])) {
                $errors[$key] = __('This address is already on this sign-up. Please use a different one.', 'snn-tickets');
            }
            $seen_addresses[$address] = true;
        }

        // A form with no field mapped to email cannot deliver a ticket.
        if ($email === '') {
            foreach ($data as $v) {
                if (!is_array($v) && is_email($v)) { $email = $v; break; }
            }
        }

        if ($email !== '' && !is_email($email) && !$errors) {
            $errors['_email'] = __('A valid email address is required.', 'snn-tickets');
        }

        return [$data, $errors, $name, $email];
    }

    /**
     * The people a sign-up issues tickets for, in form order.
     *
     * A "Name on the ticket" field with a name in it is one ticket. The "Ticket goes to this mail"
     * field in the same position is that ticket's address. A name without one, or a form
     * without addresses, uses the buyer's address, which is the first one. A form with no
     * names still gets one ticket, as it always has.
     *
     * @param string $buyer the sign-up's own address
     * @return array<int, array{name: string, email: string}>
     */
    public static function holders($form, $data, $buyer) {
        $names     = [];
        $addresses = [];
        foreach ($form->fields as $field) {
            $value = $data[$field['key']] ?? '';
            $text  = is_array($value) ? '' : (string)$value;
            if (($field['map_to'] ?? '') === 'name')  $names[]     = $text;
            if (($field['map_to'] ?? '') === 'email') $addresses[] = $text;
        }

        $out = [];
        foreach ($names as $i => $name) {
            if (trim($name) === '') continue;
            $address = $addresses[$i] ?? '';
            $out[]   = ['name' => $name, 'email' => $address !== '' ? $address : $buyer];
        }
        return $out ?: [['name' => '', 'email' => $buyer]];
    }

    /** Has this address signed up for the form already, or hold a ticket for the event? */
    private static function has_signed_up($form, $email) {
        global $wpdb;
        $subs = SNN_T_DB::submissions();
        $dupe = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$subs} WHERE form_id = %d AND email = %s AND status IN ('approved','pending')",
            (int)$form->id, $email
        ));
        return $dupe > 0 || SNN_T_Tickets::count_active_for_email((int)$form->list_id, $email) > 0;
    }

    /**
     * Addresses on the sign-up that already have a sign-up or a ticket for this event, as
     * errors under their own fields. Only checked while "one ticket per email" is on.
     *
     * @return array<string, string> errors keyed by field key
     */
    public static function taken_addresses($form, $data) {
        $errors = [];
        if (empty($form->settings['one_per_email'])) return $errors;

        foreach ($form->fields as $field) {
            $key = $field['key'];
            if (($field['map_to'] ?? '') !== 'email' || empty($data[$key]) || !is_string($data[$key])) continue;
            if (self::has_signed_up($form, $data[$key])) {
                $errors[$key] = $form->settings['duplicate_message'];
            }
        }
        return $errors;
    }

    /**
     * The fields one person fills in: the first "Name on the ticket" field and the first
     * "Ticket goes to this mail" field, in form order. "+ Add person" copies these.
     */
    private static function person_fields($form) {
        $out  = [];
        $seen = [];
        foreach ($form->fields as $field) {
            $role = $field['map_to'] ?? '';
            if (in_array($role, ['name', 'email'], true) && !isset($seen[$role])) {
                $seen[$role] = true;
                $out[] = $field;
            }
        }
        return $out;
    }

    /** The key of the field the added people go after, or '' when the form has no person fields. */
    private static function person_anchor($form) {
        $fields = self::person_fields($form);
        return $fields ? (string)$fields[count($fields) - 1]['key'] : '';
    }

    /** Person $n's copy of a person field. $n may be "__N__", the placeholder in the template. */
    private static function person_copy($field, $n) {
        $label = (string)$field['label'];
        $label = preg_match('/\b1\b/', $label)
            ? preg_replace('/\b1\b/', (string)$n, $label, 1)
            : $label . ' (' . sprintf(__('Person %s', 'snn-tickets'), $n) . ')';
        $field['key']      = $field['key'] . '_p' . $n;
        $field['label']    = $label;
        $field['autofill'] = false;
        $field['default']  = '';
        return $field;
    }

    /** Print person $n: a line, then their name and address. */
    private static function render_person($form, $n, $old, $errors) {
        echo '<div class="snn-person" data-n="' . esc_attr($n) . '"><div class="snn-person-line" role="separator"></div>';
        foreach (self::person_fields($form) as $field) {
            $copy = self::person_copy($field, $n);
            self::render_field($copy, $old[$copy['key']] ?? null, $errors[$copy['key']] ?? '');
        }
        echo '</div>';
    }

    /**
     * How many people a sign-up names: 1, plus each added person posted.
     * Added people are numbered 2, 3, ... without gaps.
     */
    public static function posted_people($form, $raw) {
        $fields = self::person_fields($form);
        $raw    = (array)$raw;
        $n      = 1;
        while ($fields && $n < 100) {
            $next = false;
            foreach ($fields as $field) {
                if (array_key_exists($field['key'] . '_p' . ($n + 1), $raw)) $next = true;
            }
            if (!$next) break;
            $n++;
        }
        return $n;
    }

    /** The form's fields with people 2..$people added right after the first person's fields. */
    public static function expand_fields($form, $people) {
        $after  = self::person_anchor($form);
        $person = self::person_fields($form);
        $out    = [];
        foreach ($form->fields as $field) {
            $out[] = $field;
            if ($after !== '' && $field['key'] === $after) {
                for ($n = 2; $n <= $people; $n++) {
                    foreach ($person as $pf) $out[] = self::person_copy($pf, $n);
                }
            }
        }
        return $out;
    }

    /** Is there a place for $people more tickets? */
    private static function has_room($form, $people) {
        $max = (int)$form->settings['max_tickets'];
        return $max <= 0 || self::issued_count($form) + $people <= $max;
    }

    /** The placement code, order ID and placement type a link or a posted form carries. */
    public static function placement_link($src, $code_key = 'code', $order_key = 'orderid', $type_key = 'placement_type') {
        $get = function ($k) use ($src) { return isset($src[$k]) && is_scalar($src[$k]) ? (string)wp_unslash($src[$k]) : ''; };
        return [
            'code'     => substr(preg_replace('/[^A-Za-z0-9,]/', '', $get($code_key)), 0, 400),
            'order_id' => max(0, (int)$get($order_key)),
            'type'     => substr(preg_replace('/[^a-z,]/', '', strtolower($get($type_key))), 0, 40),
        ];
    }

    /**
     * Save one sign-up record per person who gets a ticket. Each record is a sign-up of its
     * own, so approval, People, spot counts and claims keep to one person and one ticket per
     * record. With a placement code, each record claims an invite nobody else holds. The
     * unique key refuses a taken invite, so the next free one is tried. If a record cannot be
     * saved, the ones already saved are removed, and nothing is left half done.
     *
     * @param array $holders from holders()
     * @return int[] the record ids, or [] when the sign-up could not be saved
     */
    public static function create_sign_ups($form, $decision, $holders, $data, $placement_code) {
        $status  = $decision === 'approved' ? 'approved' : ($decision === 'rejected' ? 'rejected' : 'pending');
        // A declined sign-up holds no invite, but still keeps its code, as it always has.
        $pool    = is_array($placement_code) ? array_values($placement_code) : ($placement_code !== '' ? [$placement_code] : []);
        $claim   = $pool && $decision !== 'rejected';
        $invites = (int)$form->settings['invites_per_code'];
        $ids     = [];

        foreach ($holders as $holder) {
            $base = [
                'form_id'        => (int)$form->id,
                'status'         => $status,
                'name'           => $holder['name'],
                'email'          => $holder['email'],
                'data'           => $data,
                'ip'             => SNN_T_Tickets::client_ip(),
                'placement_code' => $pool ? $pool[0] : '',
            ];

            $sid = 0;
            if ($claim) {
                // An order link holds several codes: their invites are used one code after the other.
                foreach ($pool as $code) {
                    $max = SNN_T_Placements::invites_for($code, $invites);
                    for ($slot = 1; $slot <= $max && !$sid; $slot++) {
                        // An invite someone already holds is skipped, so the database is not asked to refuse it.
                        if (SNN_T_Placements::slot_taken($code, $slot)) continue;
                        $sid = SNN_T_Submissions::create(['placement_code' => $code] + $base + ['placement_slot' => $slot]);
                        // Refused for any reason other than a taken invite: another invite will not help.
                        if (!$sid && !SNN_T_Placements::slot_taken($code, $slot)) break 2;
                    }
                    if ($sid) break;
                }
            } else {
                $sid = SNN_T_Submissions::create($base + ['placement_slot' => null]);
            }

            if (!$sid) {
                global $wpdb;
                foreach ($ids as $made) {
                    $wpdb->delete(SNN_T_DB::submissions(), ['id' => (int)$made], ['%d']);
                }
                return [];
            }
            $ids[] = $sid;
        }

        return $ids;
    }

    private static function submit_rate_ok() {
        $key  = 'snn_t_sub_' . md5(SNN_T_Tickets::client_ip());
        $hits = (int)get_transient($key);
        if ($hits >= 10) return false;
        set_transient($key, $hits + 1, 10 * MINUTE_IN_SECONDS);
        return true;
    }

    /**
     * The per-form subject/body pair for a mail role, or null when the form
     * has not overridden that role's wording.
     */
    public static function mail_override($form, $role) {
        if (!$form || !in_array($role, ['confirmation', 'ticket'], true)) return null;

        $subject = trim((string)($form->settings[$role . '_subject'] ?? ''));
        $body    = trim((string)($form->settings[$role . '_body'] ?? ''));
        if ($subject === '' && $body === '') return null;

        return ['subject' => $subject, 'body' => $body];
    }

    public static function list_name($list_id) {
        global $wpdb;
        $lists = SNN_T_DB::lists();
        return (string)$wpdb->get_var($wpdb->prepare("SELECT name FROM {$lists} WHERE id = %d", (int)$list_id));
    }

    /** The "notice to you" email, per the event's settings. */
    public static function notify_admin($form, $submission_id, $name, $email, $status) {
        $event = SNN_T_Events::get((int)$form->list_id);
        if (!$event) return;
        $cfg = SNN_T_Events::emails($event)['admin'];
        if (empty($cfg['on'])) return;
        if ($cfg['when'] === 'waiting' && $status !== 'pending') return;

        $labels = [
            'approved' => __('Ticket sent', 'snn-tickets'),
            'pending'  => __('Waiting for your approval', 'snn-tickets'),
            'rejected' => __('Declined by your rules', 'snn-tickets'),
        ];
        foreach (SNN_T_Events::admin_recipients($event) as $to) {
            SNN_T_Mailer::send_event_email('admin', (int)$form->list_id, [
                'name'          => $name,
                'email'         => $email,
                'to_email'      => $to,
                'form_name'     => $form->name,
                'status'        => $labels[$status] ?? $status,
                'submission_id' => $submission_id,
                'person'        => 's' . (int)$submission_id,
            ]);
        }
    }

    private static function bounce($redirect, $form_id, $result) {
        if (self::$ajax) {
            $form = self::$current_form;
            $messages = $form ? self::messages($form) : [];
            list($kind, $text) = $messages[$result] ?? ['err', __('Something went wrong. Please try again.', 'snn-tickets')];
            wp_send_json_success([
                'result'  => $result,
                'kind'    => $kind,
                'message' => $text,
                'final'   => in_array($result, ['approved', 'pending', 'rejected', 'full'], true),
            ]);
        }

        wp_safe_redirect(add_query_arg([
            'snn_form'   => (int)$form_id,
            'snn_result' => $result,
        ], $redirect) . '#snn-form-' . (int)$form_id);
        exit;
    }

    private static function bounce_with_errors($redirect, $form_id, $errors, $values) {
        if (self::$ajax) {
            wp_send_json_success(['result' => 'invalid', 'errors' => $errors]);
        }

        $token = wp_generate_password(12, false, false);
        set_transient('snn_t_err_' . $token, [
            'errors' => $errors,
            'values' => $values,
        ], 5 * MINUTE_IN_SECONDS);

        wp_safe_redirect(add_query_arg([
            'snn_form' => (int)$form_id,
            'snn_err'  => $token,
        ], $redirect) . '#snn-form-' . (int)$form_id);
        exit;
    }
}
