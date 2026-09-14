<?php

if (!defined('ABSPATH')) {
    exit;
}

class WC_Xendit_PG_API
{
    const DEFAULT_TIME_OUT = 70;

    /** @var string $tpi_gateway_domain */
    protected $tpi_gateway_domain = '';

    /** @var mixed|string $developmentmode */
    protected $developmentmode = '';

    /** @var mixed|string $secret_api_key */
    protected $secret_api_key;

    /** @var mixed|string $public_api_key */
    protected $public_api_key;

    /** @var mixed|string $for_user_id */
    protected $for_user_id;

    /** @var array|mixed $oauth_data */
    protected $oauth_data;

    /** @var string $environment */
    protected $environment;

    /** @var string|null $cached_access_token In-process token cache to avoid redundant DB reads */
    protected $cached_access_token = null;

    /** @var string|null $cached_token_expires_at Expiry timestamp for the cached access token */
    protected $cached_token_expires_at = null;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->tpi_gateway_domain = $this->get_tpi_gateway_domain_url();
        $main_settings = get_option('woocommerce_xendit_gateway_settings');
        $this->developmentmode = $main_settings['developmentmode'] ?? '';

        // old API keys are not deleted from DB but are hidden & no longer editable from settings
        $this->secret_api_key   = $this->developmentmode == 'yes'
            ? ($main_settings['secret_key_dev'] ?? '') : ($main_settings['secret_key'] ?? '');
        $this->public_api_key   = $this->developmentmode == 'yes'
            ? ($main_settings['api_key_dev'] ?? '') : ($main_settings['api_key'] ?? '');

        $this->for_user_id      = $main_settings['on_behalf_of'] ?? '';

        // since version 2.27.0
        $oauth_data = WC_Xendit_Oauth::getXenditOAuth();

        if (!empty($oauth_data)) {
            $this->oauth_data = $this->developmentmode == 'yes' ? $oauth_data['oauth_data_development'] : $oauth_data['oauth_data_production'];
        } else {
            $this->oauth_data = [];
        }
        $this->environment = $this->developmentmode == 'yes' ? "DEVELOPMENT" : "PRODUCTION";

        if (empty($this->oauth_data["environment"])) {
            $this->oauth_data["environment"] = $this->environment;
        }
    }

    /**
     * Return url for tpi gateway domain API
     * @return string
     */
    public function get_tpi_gateway_domain_url() {
        return XENDIT_ENV == 'staging'
            ? XENDIT_TPI_GATEWAY_URL_STAGING
            : XENDIT_TPI_GATEWAY_URL_PRODUCTION;
    }

    public function createCheckoutSession($body, $header = [])
    {
        $end_point = $this->tpi_gateway_domain.'/woocommerce/checkout';

        $payload = json_encode($body);
        $default_header = $this->defaultHeader();

        $args = array(
            'headers' => array_merge($default_header, $header),
            'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT,
            'body' => $payload
        );

        try {
            $response = wp_remote_post($end_point, $args);
            $this->handleNetworkError($response);
            return json_decode($response['body'], true);
        } catch (Exception $e) {
            throw new Exception(esc_html($e->getMessage()));
        }
    }

    /**
     * Create a WooCommerce refund via TPI Service
     *
     * @param array $body
     * @return array
     * @throws Exception
     */
    public function createWooCommerceRefund($body)
    {
        $end_point = $this->tpi_gateway_domain.'/woocommerce/refund';

        $payload = json_encode($body);
        $default_header = $this->defaultHeader();

        $args = array(
            'headers' => $default_header,
            'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT,
            'body' => $payload
        );

        try {
            $response = wp_remote_post($end_point, $args);
            $this->handleNetworkError($response);
            return json_decode($response['body'], true);
        } catch (Exception $e) {
            throw new Exception(esc_html($e->getMessage()));
        }
    }

    /**
     * Post a site info
     *
     * @param array $body
     * @return array
     * @throws Exception
     */
    public function createPluginInfo($body)
    {
        $end_point = $this->tpi_gateway_domain.'/tpi/log/plugin-info';

        $args = array(
            'headers' => $this->defaultHeader(),
            'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT,
            'body' => json_encode([
                'data' => (object) $body
            ])
        );
        try {
            $response = wp_remote_post($end_point, $args);
            $jsonResponse = json_decode($response['body'], true);

            if (isset($jsonResponse['error_code'])) {
                $jsonResponse['message'] = array($jsonResponse['message']);
                throw new Exception(json_encode($jsonResponse));
            }
        } catch (Exception $e) {
            throw new Exception(esc_html($e->getMessage()));
        }

        return $jsonResponse;
    }

    /*******************************************************************************
     * Xendit OAuth
     *******************************************************************************
     * @throws Exception
     */
    public function getAccessToken($body)
    {
        $end_point = $this->tpi_gateway_domain.'/tpi/authorization/xendit/token';

        $args = array(
          'headers' => array('content-type' => 'application/json'),
          'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT,
          'body' => json_encode($body)
        );

        try {
            $response = wp_remote_post($end_point, $args);
            $this->handleNetworkError($response);
            return json_decode($response['body'], true);
        } catch (Exception $e) {
            throw new Exception(esc_html($e->getMessage()));
        }
    }

    /**
     * @return mixed
     * @throws Exception
     */
    public function uninstallApp()
    {
        $app_id = XENDIT_INTEGRATION_APP_ID_PRODUCTION;
        if (XENDIT_ENV == 'staging') {
            $app_id = XENDIT_INTEGRATION_APP_ID_STAGING;
        }

        $end_point = $this->tpi_gateway_domain.'/tpi/marketplace/integrations/'.$app_id.'/uninstall';

        $args = array(
            'headers' => $this->defaultHeader(),
            'method' => 'DELETE',
            'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT
        );

        try {
            $response = wp_remote_request($end_point, $args);
            $this->handleNetworkError($response);
            return json_decode($response['body'], true);
        } catch (Exception $e) {
            throw new Exception(esc_html($e->getMessage()));
        }
    }

    /*******************************************************************************
        General
     *******************************************************************************/
    /**
     * Default Header
     *
     * @param $usePublicKey
     * @param $version
     * @return array
     * @throws Exception
     */
    public function defaultHeader($usePublicKey = false, $version = '')
    {
        $default_header = array(
            'content-type' => 'application/json',
            'x-plugin-name' => 'WOOCOMMERCE',
            'x-plugin-version' => WC_XENDIT_PG_VERSION
        );

        if ($usePublicKey) { // prioritize use of public key than oauth data for CC requests
            $default_header['Authorization'] = 'Basic '.base64_encode($this->public_api_key.':');
        } else {
            if (!empty($this->oauth_data['refresh_token'])) {
                $access_token = null;

                // 1. Instance cache — reuse within the same PHP request
                if (!empty($this->cached_access_token)
                    && !empty($this->cached_token_expires_at)
                    && strtotime($this->cached_token_expires_at) > time()) {
                    $access_token = $this->cached_access_token;
                }
                // 2. Stored token is still valid — skip the HTTP call
                elseif (!empty($this->oauth_data['access_token'])
                    && !empty($this->oauth_data['expires_at'])
                    && strtotime($this->oauth_data['expires_at']) > time()) {
                    $access_token = $this->oauth_data['access_token'];
                    $this->cached_access_token     = $access_token;
                    $this->cached_token_expires_at = $this->oauth_data['expires_at'];
                }
                // 3. Token is expired or missing — fetch a new one
                else {
                    $oauthBody = array(
                        "oauth_data" => $this->oauth_data,
                        "platform"   => "WOOCOMMERCE"
                    );
                    $oauth = $this->getAccessToken($oauthBody);

                    $access_token = $oauth['access_token'];

                    // Merge all fields returned by the token endpoint into oauth_data
                    foreach (['access_token', 'refresh_token', 'expires_at', 'token_type', 'scope'] as $field) {
                        if (!empty($oauth[$field])) {
                            $this->oauth_data[$field] = $oauth[$field];
                        }
                    }

                    // Persist the refreshed token back to DB
                    $this->persistOAuthData();

                    // Warm the instance cache
                    $this->cached_access_token     = $access_token;
                    $this->cached_token_expires_at = $this->oauth_data['expires_at'] ?? null;
                }

                $default_header['authorization-type'] = "OAuth";
                $default_header['Authorization']      = 'Bearer '.$access_token;
            } else {
                $default_header['authorization-type'] = "ApiKey";
                $default_header['Authorization'] = 'Basic '.base64_encode($this->secret_api_key.':');
            }
        }

        if (!empty($version)) {
            $default_header['x-api-version'] = $version;
        }

        if ($this->for_user_id) {
            $default_header['for-user-id'] = $this->for_user_id;
        }
        return $default_header;
    }

    /**
     * @param $response
     * @return void
     * @throws Exception
     */
    public function handleNetworkError($response)
    {
        if (is_wp_error($response) || empty($response['body'])) {
            throw new Exception('We encountered an issue while processing the checkout. Please contact us. Code: 100007');
        }
    }

    /**
     * @return bool
     */
    public function isCredentialExist(): bool
    {
        return (!empty($this->secret_api_key) || !empty($this->oauth_data['refresh_token']));
    }

    /**
     * Persist the current (possibly refreshed) oauth_data slice back to the DB.
     *
     * Reads the full stored envelope, replaces the active environment slice
     * (oauth_data_production or oauth_data_development) with the current
     * $this->oauth_data, and writes the envelope back via WC_Xendit_Oauth.
     *
     * @return void
     */
    private function persistOAuthData(): void
    {
        $stored = WC_Xendit_Oauth::getXenditOAuth();
        if (empty($stored)) {
            return;
        }

        $env_key = $this->developmentmode == 'yes'
            ? 'oauth_data_development'
            : 'oauth_data_production';

        $stored[$env_key] = $this->oauth_data;

        WC_Xendit_Oauth::updateXenditOAuth(['oauth_data' => $stored]);
    }

    /**
     * @param $sub_account_id
     * @return array|mixed
     * @throws Exception
     */
    public function getSubAccount($sub_account_id)
    {
        $end_point = $this->tpi_gateway_domain.'/tpi/business/sub_account/'.$sub_account_id;
        $args = array(
            'headers' => $this->defaultHeader(),
            'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT
        );

        $response = wp_remote_get($end_point, $args);
        if (is_wp_error($response) || empty($response['body'])) {
            return array();
        }

        return json_decode($response['body'], true);
    }

    /**
     * @return array|mixed
     * @throws Exception
     */
    public function getMerchant()
    {
        $end_point = $this->tpi_gateway_domain.'/tpi/business';
        $args = array(
            'headers' => $this->defaultHeader(),
            'timeout' => WC_Xendit_PG_API::DEFAULT_TIME_OUT
        );

        $response = wp_remote_get($end_point, $args);
        if (is_wp_error($response) || empty($response['body'])) {
            return array();
        }

        return json_decode($response['body'], true);
    }
}
