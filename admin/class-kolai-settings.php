<?php
/**
 * Register all settings for the plugin
 *
 * @package    Kolai
 * @subpackage Kolai/admin
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Register all settings for the plugin
 */
class Kolai_Settings {
    
    /**
     * The ID of this plugin
     *
     * @var string
     */
    private $plugin_name;
    
    /**
     * The version of this plugin
     *
     * @var string
     */
    private $version;
    
    /**
     * Initialize the class and set its properties
     *
     * @param string $plugin_name The name of this plugin
     * @param string $version     The version of this plugin
     */
    public function __construct($plugin_name, $version) {
        $this->plugin_name = $plugin_name;
        $this->version = $version;
    }
    
    /**
     * Register all settings
     */
    public function register_settings() {
        // Register API Key setting
        register_setting(
            'kolai_settings_group',
            'kolai_api_key',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );
        
        // Register Secret Key setting. The field is masked and a blank submission
        // keeps the existing secret, so it is never echoed back into the page.
        register_setting(
            'kolai_settings_group',
            'kolai_secret_key',
            array(
                'type' => 'string',
                'sanitize_callback' => array($this, 'sanitize_secret_key'),
                'default' => ''
            )
        );
        
        // Add settings section
        add_settings_section(
            'kolai_api_section',
            __('API Ayarları', 'kolai'),
            array($this, 'render_section_callback'),
            'kolai-settings'
        );
        
        // Add API Key field
        add_settings_field(
            'kolai_api_key',
            __('API Key', 'kolai'),
            array($this, 'render_api_key_field'),
            'kolai-settings',
            'kolai_api_section',
            array('label_for' => 'kolai_api_key')
        );
        
        // Add Secret Key field
        add_settings_field(
            'kolai_secret_key',
            __('Secret Key', 'kolai'),
            array($this, 'render_secret_key_field'),
            'kolai-settings',
            'kolai_api_section',
            array('label_for' => 'kolai_secret_key')
        );

        register_setting(
            'kolai_settings_group',
            'kolai_clarification_text_page_id',
            array(
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'default' => 0
            )
        );

        add_settings_field(
            'kolai_clarification_text_page_id',
            __('Aydinlatma Metni Sayfasi', 'kolai'),
            array($this, 'render_clarification_text_page_field'),
            'kolai-settings',
            'kolai_api_section',
            array('label_for' => 'kolai_clarification_text_page_id')
        );

        // iyzico refund/cancel credentials
        register_setting(
            'kolai_settings_group',
            'kolai_iyzico_api_key',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        register_setting(
            'kolai_settings_group',
            'kolai_iyzico_secret_key',
            array(
                'type' => 'string',
                'sanitize_callback' => array($this, 'sanitize_iyzico_secret_key'),
                'default' => ''
            )
        );

        register_setting(
            'kolai_settings_group',
            'kolai_iyzico_environment',
            array(
                'type' => 'string',
                'sanitize_callback' => array($this, 'sanitize_iyzico_environment'),
                'default' => 'sandbox'
            )
        );

        add_settings_section(
            'kolai_iyzico_section',
            __('iyzico Iade / Iptal Ayarlari', 'kolai'),
            array($this, 'render_iyzico_section_callback'),
            'kolai-settings'
        );

        add_settings_field(
            'kolai_iyzico_api_key',
            __('iyzico API Key', 'kolai'),
            array($this, 'render_iyzico_api_key_field'),
            'kolai-settings',
            'kolai_iyzico_section',
            array('label_for' => 'kolai_iyzico_api_key')
        );

        add_settings_field(
            'kolai_iyzico_secret_key',
            __('iyzico Secret Key', 'kolai'),
            array($this, 'render_iyzico_secret_key_field'),
            'kolai-settings',
            'kolai_iyzico_section',
            array('label_for' => 'kolai_iyzico_secret_key')
        );

        add_settings_field(
            'kolai_iyzico_environment',
            __('iyzico Ortam', 'kolai'),
            array($this, 'render_iyzico_environment_field'),
            'kolai-settings',
            'kolai_iyzico_section',
            array('label_for' => 'kolai_iyzico_environment')
        );

        // Shipping method toggles — scope: only the kolai /shipment-options endpoint.
        register_setting(
            'kolai_settings_group',
            'kolai_shipment_method_toggles',
            array(
                'type' => 'array',
                'sanitize_callback' => array($this, 'sanitize_shipment_method_toggles'),
                'default' => array(),
            )
        );

        add_settings_section(
            'kolai_shipment_section',
            __('Kargo Yontemleri (iyzico)', 'kolai'),
            array($this, 'render_shipment_section_callback'),
            'kolai-settings'
        );

        add_settings_field(
            'kolai_shipment_method_toggles',
            __('Yontemler', 'kolai'),
            array($this, 'render_shipment_toggles_field'),
            'kolai-settings',
            'kolai_shipment_section'
        );

        // Seller info settings
        register_setting(
            'kolai_contracts_group',
            'kolai_seller_name',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_seller_address',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_seller_phone',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_seller_email',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_email',
                'default' => ''
            )
        );

        // Delivery and withdrawal settings
        register_setting(
            'kolai_contracts_group',
            'kolai_delivery_date',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_right_of_withdrawal_period',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        // Contract settings
        register_setting(
            'kolai_contracts_group',
            'kolai_contract_distance_sales',
            array(
                'type' => 'string',
                'sanitize_callback' => 'wp_kses_post',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_contract_preliminary_info',
            array(
                'type' => 'string',
                'sanitize_callback' => 'wp_kses_post',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_seller_tax_id',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        register_setting(
            'kolai_contracts_group',
            'kolai_seller_mersis_no',
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            )
        );

        // Logging settings (saved on the dedicated Logs admin page)
        register_setting(
            'kolai_logs_group',
            Kolai_Logger::OPTION_ENABLED,
            array(
                'type' => 'boolean',
                'sanitize_callback' => array($this, 'sanitize_bool'),
                'default' => 0,
            )
        );

        register_setting(
            'kolai_logs_group',
            Kolai_Logger::OPTION_LEVEL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this, 'sanitize_log_level'),
                'default' => Kolai_Logger::LEVEL_INFO,
            )
        );

        register_setting(
            'kolai_logs_group',
            Kolai_Logger::OPTION_RETENTION_DAYS,
            array(
                'type' => 'integer',
                'sanitize_callback' => array($this, 'sanitize_retention_days'),
                'default' => 7,
            )
        );

        // Meta field mapping (single array option).
        register_setting(
            'kolai_meta_map_group',
            Kolai_Meta_Keys::OPTION,
            array(
                'type' => 'array',
                'sanitize_callback' => array($this, 'sanitize_meta_field_map'),
                'default' => array(),
            )
        );

        add_settings_section(
            'kolai_meta_map_section',
            __('Meta Alan Anahtarlari', 'kolai'),
            array($this, 'render_meta_map_section_callback'),
            'kolai-meta-map'
        );

        $meta_fields = array(
            'invoice_type'          => __('Fatura Tipi', 'kolai'),
            'tax_id'                => __('Vergi / TC No (genel)', 'kolai'),
            'tckn'                  => __('TC Kimlik No (bireysel fatura)', 'kolai'),
            'vkn'                   => __('Vergi No (kurumsal fatura)', 'kolai'),
            'tax_office'            => __('Vergi Dairesi', 'kolai'),
            'payment_id'            => __('iyzico Payment ID', 'kolai'),
            'installment_count'     => __('Taksit Sayisi', 'kolai'),
            'installment_fee'       => __('Vade Farki / Indirim', 'kolai'),
            'item_transactions'     => __('Item Transactions', 'kolai'),
            'refunded_transactions' => __('Iade Kayitlari', 'kolai'),
            'cancel_result'         => __('Iptal Sonucu', 'kolai'),
        );
        foreach ($meta_fields as $field => $label) {
            add_settings_field(
                'kolai_meta_key_' . $field,
                $label,
                array($this, 'render_meta_key_field'),
                'kolai-meta-map',
                'kolai_meta_map_section',
                array('field' => $field, 'label_for' => 'kolai_meta_key_' . $field)
            );
        }

        add_settings_section(
            'kolai_meta_invoice_value_section',
            __('Fatura Tipi Deger Eslesme', 'kolai'),
            array($this, 'render_meta_invoice_value_section_callback'),
            'kolai-meta-map'
        );

        $invoice_values = array(
            'personal' => __('"personal" yerine kaydedilecek deger', 'kolai'),
            'company'  => __('"company" yerine kaydedilecek deger', 'kolai'),
        );
        foreach ($invoice_values as $canonical => $label) {
            add_settings_field(
                'kolai_invoice_value_' . $canonical,
                $label,
                array($this, 'render_invoice_value_field'),
                'kolai-meta-map',
                'kolai_meta_invoice_value_section',
                array('canonical' => $canonical, 'label_for' => 'kolai_invoice_value_' . $canonical)
            );
        }
    }

    /**
     * Sanitize the meta field map option.
     *
     * @param mixed $input
     * @return array<string,string>
     */
    public function sanitize_meta_field_map($input) {
        $clean = array();
        if (!is_array($input)) {
            return $clean;
        }
        foreach (array_keys(Kolai_Meta_Keys::DEFAULTS) as $field) {
            if (isset($input[$field])) {
                $key = Kolai_Meta_Keys::sanitize_meta_key($input[$field]);
                if ($key !== '') {
                    $clean[$field] = $key;
                }
            }
        }
        foreach (array('personal', 'company') as $canonical) {
            $field = 'invoice_value_' . $canonical;
            if (isset($input[$field])) {
                $val = sanitize_text_field($input[$field]);
                if ($val !== '') {
                    $clean[$field] = $val;
                }
            }
        }
        return $clean;
    }

    /**
     * Sanitize the shipping-method toggle map.
     *
     * Stored as { "<instance_id>": "1" | "0" }; "0" hides the method from the
     * kolai /shipment-options endpoint only. Missing keys default to enabled,
     * so a fresh install (option absent) returns every method as before.
     *
     * @param mixed $input
     * @return array<string,string>
     */
    public function sanitize_shipment_method_toggles($input) {
        $clean = array();
        if (!is_array($input)) {
            return $clean;
        }
        foreach ($input as $instance_id => $value) {
            $key = (string) absint($instance_id);
            if ($key === '0') {
                continue; // invalid / non-instance key
            }
            $clean[$key] = ($value === '1' || $value === 1) ? '1' : '0';
        }
        return $clean;
    }

    /**
     * Sanitize a checkbox/boolean value (returns 1 or 0).
     *
     * @param mixed $value
     * @return int
     */
    public function sanitize_bool($value) {
        return (!empty($value) && $value !== '0') ? 1 : 0;
    }

    /**
     * Sanitize log level — must be one of the supported constants.
     *
     * @param string $value
     * @return string
     */
    public function sanitize_log_level($value) {
        $allowed = array(
            Kolai_Logger::LEVEL_DEBUG,
            Kolai_Logger::LEVEL_INFO,
            Kolai_Logger::LEVEL_WARNING,
            Kolai_Logger::LEVEL_ERROR,
        );
        return in_array($value, $allowed, true) ? $value : Kolai_Logger::LEVEL_INFO;
    }

    /**
     * Clamp retention days to a sensible range (0 = unlimited).
     *
     * @param mixed $value
     * @return int
     */
    public function sanitize_retention_days($value) {
        $value = (int) $value;
        if ($value < 0) {
            return 0;
        }
        if ($value > 365) {
            return 365;
        }
        return $value;
    }
    
    /**
     * Sanitize the iyzico environment — must be sandbox or production.
     *
     * @param string $value
     * @return string
     */
    public function sanitize_iyzico_environment($value) {
        return ($value === 'production') ? 'production' : 'sandbox';
    }

    /**
     * Sanitize the Kolai HMAC secret. A blank submission keeps the stored value
     * (the field is masked and never repopulated), so saving other settings does
     * not wipe the secret.
     *
     * @param mixed $value
     * @return string
     */
    public function sanitize_secret_key($value) {
        // Explicit "clear" checkbox; the Settings API verified the options nonce
        // before this callback runs.
        if (isset($_POST['kolai_clear_secret_key'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return '';
        }
        $value = sanitize_text_field((string) $value);
        if ($value === '') {
            return (string) get_option('kolai_secret_key', '');
        }
        return $value;
    }

    /**
     * Sanitize the iyzico refund/cancel secret. Blank submission keeps the stored
     * value (masked field, never repopulated).
     *
     * @param mixed $value
     * @return string
     */
    public function sanitize_iyzico_secret_key($value) {
        // Explicit "clear" checkbox; the Settings API verified the options nonce
        // before this callback runs.
        if (isset($_POST['kolai_clear_iyzico_secret_key'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return '';
        }
        $value = sanitize_text_field((string) $value);
        if ($value === '') {
            return (string) get_option('kolai_iyzico_secret_key', '');
        }
        return $value;
    }

    /**
     * Render the section description
     */
    public function render_section_callback() {
        echo '<p>' . esc_html__('Kolai API entegrasyonu için gerekli bilgileri girin.', 'kolai') . '</p>';
    }

    /**
     * Render the iyzico section description
     */
    public function render_iyzico_section_callback() {
        echo '<p>' . esc_html__('Siparis iade ve iptal islemlerinin iyzico\'ya iletilmesi icin iyzico API bilgilerinizi girin.', 'kolai') . '</p>';
    }

    /**
     * Render iyzico API Key field
     */
    public function render_iyzico_api_key_field() {
        $api_key = get_option('kolai_iyzico_api_key', '');
        ?>
        <input type="text"
               name="kolai_iyzico_api_key"
               id="kolai_iyzico_api_key"
               value="<?php echo esc_attr($api_key); ?>"
               class="regular-text"
               placeholder="<?php esc_attr_e('iyzico API Key girin', 'kolai'); ?>" />
        <p class="description"><?php esc_html_e('iyzico API Key\'inizi buraya girin.', 'kolai'); ?></p>
        <?php
    }

    /**
     * Render iyzico Secret Key field
     */
    public function render_iyzico_secret_key_field() {
        $has_secret = get_option('kolai_iyzico_secret_key', '') !== '';
        ?>
        <input type="password"
               name="kolai_iyzico_secret_key"
               id="kolai_iyzico_secret_key"
               value=""
               autocomplete="new-password"
               class="regular-text"
               placeholder="<?php echo esc_attr($has_secret ? __('Kayitli — degistirmek icin yeni deger girin', 'kolai') : __('iyzico Secret Key girin', 'kolai')); ?>" />
        <p class="description">
            <?php
            echo $has_secret
                ? esc_html__('Bir gizli anahtar kayitli. Bos birakirsaniz mevcut anahtar korunur.', 'kolai')
                : esc_html__('iyzico Secret Key\'inizi buraya girin.', 'kolai');
            ?>
        </p>
        <?php if ($has_secret) : ?>
            <label class="kolai-clear-secret">
                <input type="checkbox" name="kolai_clear_iyzico_secret_key" value="1" />
                <?php esc_html_e('Kayitli iyzico Secret Key\'i sil', 'kolai'); ?>
            </label>
        <?php endif; ?>
        <?php
    }

    /**
     * Render iyzico environment selector
     */
    public function render_iyzico_environment_field() {
        $environment = get_option('kolai_iyzico_environment', 'sandbox');
        ?>
        <select name="kolai_iyzico_environment" id="kolai_iyzico_environment">
            <option value="sandbox" <?php selected($environment, 'sandbox'); ?>><?php esc_html_e('Sandbox (Test)', 'kolai'); ?></option>
            <option value="production" <?php selected($environment, 'production'); ?>><?php esc_html_e('Production (Canli)', 'kolai'); ?></option>
        </select>
        <p class="description"><?php esc_html_e('Test icin Sandbox, canli islemler icin Production secin.', 'kolai'); ?></p>
        <?php
    }

    /**
     * Render the shipping-methods section description.
     */
    public function render_shipment_section_callback() {
        echo '<p>' . esc_html__('Bu liste yalnizca iyzico /shipment-options ucunu etkiler; WooCommerce odeme (checkout) akisi degismez. Isaretli yontemler uca cikar.', 'kolai') . '</p>';
    }

    /**
     * Render one enable/disable checkbox per active WooCommerce shipping method,
     * grouped by zone. Uses the hidden+checkbox idiom so an unchecked box still
     * submits "0" (WordPress drops unchecked checkboxes from POST otherwise).
     */
    public function render_shipment_toggles_field() {
        if (!class_exists('WC_Shipping_Zones')) {
            echo '<p>' . esc_html__('WooCommerce aktif degil; kargo yontemleri listelenemiyor.', 'kolai') . '</p>';
            return;
        }

        $toggles = get_option('kolai_shipment_method_toggles', array());
        if (!is_array($toggles)) {
            $toggles = array();
        }

        // Same enumeration as shipping-service.php: real zones + Rest of the World (0).
        $zone_ids = array();
        foreach (WC_Shipping_Zones::get_zones() as $zone_data) {
            $zone_ids[] = isset($zone_data['zone_id']) ? $zone_data['zone_id'] : $zone_data['id'];
        }
        $zone_ids[] = 0;

        $rendered_any = false;
        foreach ($zone_ids as $zone_id) {
            $zone = WC_Shipping_Zones::get_zone($zone_id);
            if (!$zone) {
                continue;
            }
            $methods = $zone->get_shipping_methods(true); // enabled-only: matches what the endpoint can return
            if (empty($methods)) {
                continue;
            }
            $rendered_any = true;
            echo '<h4 style="margin:1em 0 .3em;">' . esc_html($zone->get_zone_name()) . '</h4>';
            foreach ($methods as $method) {
                $id    = (string) $method->instance_id;
                $name  = 'kolai_shipment_method_toggles[' . $id . ']';
                $on    = !(isset($toggles[$id]) && $toggles[$id] === '0');
                $label = !empty($method->title) ? $method->title : $method->get_method_title();
                ?>
                <label style="display:block;margin:.2em 0;">
                    <input type="hidden" name="<?php echo esc_attr($name); ?>" value="0">
                    <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked($on); ?>>
                    <?php echo esc_html($label); ?>
                </label>
                <?php
            }
        }

        if (!$rendered_any) {
            echo '<p>' . esc_html__('Aktif kargo yontemi bulunamadi. WooCommerce > Kargo altindan yontem ekleyin.', 'kolai') . '</p>';
        }
    }

    /**
     * Render the meta map section description
     */
    public function render_meta_map_section_callback() {
        echo '<p>' . esc_html__('Siparis verilerinin kaydedilecegi meta anahtar adlarini buradan ozellestirebilirsiniz. Bos birakirsaniz varsayilan anahtarlar kullanilir.', 'kolai') . '</p>';
        echo '<p><em>' . esc_html__('Not: Anahtar adini degistirmek yalnizca bundan sonra olusturulacak/guncellenecek siparisleri etkiler; mevcut siparislerdeki veriler eski anahtarda kalir.', 'kolai') . '</em></p>';
        echo '<p><em>' . esc_html__('TC Kimlik No / Vergi No: doldurursaniz bireysel faturada TCKN, kurumsal faturada VKN ayri anahtarlara yazilir. Bos birakirsaniz her ikisi de "Vergi / TC No (genel)" anahtarina kaydedilir.', 'kolai') . '</em></p>';
    }

    /**
     * Render the invoice value mapping section description
     */
    public function render_meta_invoice_value_section_callback() {
        echo '<p>' . esc_html__('Fatura tipi degerini diger eklentilerinizin bekledigi degerlerle eslestirin. Bos birakirsaniz "personal" / "company" olarak kaydedilir.', 'kolai') . '</p>';
    }

    /**
     * Render a single meta key text field.
     *
     * @param array $args
     */
    public function render_meta_key_field($args) {
        $field   = isset($args['field']) ? $args['field'] : '';
        $default = isset(Kolai_Meta_Keys::DEFAULTS[$field]) ? Kolai_Meta_Keys::DEFAULTS[$field] : '';
        $map     = get_option(Kolai_Meta_Keys::OPTION, array());
        $value   = (is_array($map) && isset($map[$field])) ? $map[$field] : '';
        $name    = Kolai_Meta_Keys::OPTION . '[' . $field . ']';
        ?>
        <input type="text"
               name="<?php echo esc_attr($name); ?>"
               id="<?php echo esc_attr('kolai_meta_key_' . $field); ?>"
               value="<?php echo esc_attr($value); ?>"
               class="regular-text"
               placeholder="<?php echo esc_attr($default); ?>" />
        <p class="description">
            <?php
            /* translators: %s: default meta key */
            printf(esc_html__('Varsayilan: %s', 'kolai'), '<code>' . esc_html($default) . '</code>');
            ?>
        </p>
        <?php
    }

    /**
     * Render a single invoice value mapping field.
     *
     * @param array $args
     */
    public function render_invoice_value_field($args) {
        $canonical = isset($args['canonical']) ? $args['canonical'] : '';
        $field     = 'invoice_value_' . $canonical;
        $default   = isset(Kolai_Meta_Keys::INVOICE_VALUE_DEFAULTS[$canonical]) ? Kolai_Meta_Keys::INVOICE_VALUE_DEFAULTS[$canonical] : '';
        $map       = get_option(Kolai_Meta_Keys::OPTION, array());
        $value     = (is_array($map) && isset($map[$field])) ? $map[$field] : '';
        $name      = Kolai_Meta_Keys::OPTION . '[' . $field . ']';
        ?>
        <input type="text"
               name="<?php echo esc_attr($name); ?>"
               id="<?php echo esc_attr('kolai_invoice_value_' . $canonical); ?>"
               value="<?php echo esc_attr($value); ?>"
               class="regular-text"
               placeholder="<?php echo esc_attr($default); ?>" />
        <p class="description">
            <?php
            /* translators: %s: default invoice value */
            printf(esc_html__('Varsayilan: %s', 'kolai'), '<code>' . esc_html($default) . '</code>');
            ?>
        </p>
        <?php
    }

    /**
     * Render API Key field
     */
    public function render_api_key_field() {
        $api_key = get_option('kolai_api_key', '');
        ?>
        <input type="text" 
               name="kolai_api_key" 
               id="kolai_api_key" 
               value="<?php echo esc_attr($api_key); ?>" 
               class="regular-text" 
               placeholder="<?php esc_attr_e('API Key girin', 'kolai'); ?>" />
        <p class="description"><?php esc_html_e('Kolai API Key\'inizi buraya girin.', 'kolai'); ?></p>
        <?php
    }
    
    /**
     * Render Secret Key field
     */
    public function render_secret_key_field() {
        $has_secret = get_option('kolai_secret_key', '') !== '';
        ?>
        <input type="password"
               name="kolai_secret_key"
               id="kolai_secret_key"
               value=""
               autocomplete="new-password"
               class="regular-text"
               placeholder="<?php echo esc_attr($has_secret ? __('Kayitli — degistirmek icin yeni deger girin', 'kolai') : __('Secret Key girin', 'kolai')); ?>" />
        <p class="description">
            <?php
            echo $has_secret
                ? esc_html__('Bir gizli anahtar kayitli. Bos birakirsaniz mevcut anahtar korunur.', 'kolai')
                : esc_html__('Kolai Secret Key\'inizi buraya girin.', 'kolai');
            ?>
        </p>
        <?php if ($has_secret) : ?>
            <label class="kolai-clear-secret">
                <input type="checkbox" name="kolai_clear_secret_key" value="1" />
                <?php esc_html_e('Kayitli Kolai Secret Key\'i sil', 'kolai'); ?>
            </label>
        <?php endif; ?>
        <?php
    }

    /**
     * Render Clarification Text page field
     */
    public function render_clarification_text_page_field() {
        $selected_page_id = absint(get_option('kolai_clarification_text_page_id', 0));
        $pages = get_pages(array(
            'sort_column' => 'post_title',
            'post_status' => array('publish'),
        ));
        ?>
        <select name="kolai_clarification_text_page_id"
                id="kolai_clarification_text_page_id">
            <option value="0"><?php esc_html_e('Sayfa secin', 'kolai'); ?></option>
            <?php foreach ($pages as $page) : ?>
                <option value="<?php echo esc_attr($page->ID); ?>" <?php selected($selected_page_id, $page->ID); ?>>
                    <?php echo esc_html($page->post_title); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php esc_html_e('API icin var olan sayfalardan bir Aydinlatma Metni sayfasi secin.', 'kolai'); ?></p>
        <?php if ($selected_page_id) : ?>
            <?php $page_url = get_permalink($selected_page_id); ?>
            <?php if ($page_url) : ?>
                <p class="description">
                    <?php esc_html_e('Secili sayfa linki:', 'kolai'); ?>
                    <a href="<?php echo esc_url($page_url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($page_url); ?></a>
                </p>
            <?php endif; ?>
        <?php endif; ?>
        <?php
    }
}
