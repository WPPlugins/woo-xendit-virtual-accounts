<?php
if (!defined('ABSPATH')) {
    exit;
}

define('XENDIT_ENV', 'production');
define('LOCAL_MODE', false);
define("XENDIT_TPI_GATEWAY_URL_PRODUCTION", "https://tpi-gateway.xendit.co");
define("XENDIT_DASHBOARD_URL_PRODUCTION", "https://dashboard.xendit.co");
define("XENDIT_OAUTH_CLIENT_ID_PRODUCTION", "906468d0-fefd-4179-ba4e-407ef194ab85");
define("XENDIT_OAUTH_REDIRECTION_URL_PATH", "/tpi/authorization/xendit/redirect/v2");
define("XENDIT_INTEGRATION_APP_ID_PRODUCTION", "61e12bf5bfd5ff82ab9d6d15");
define('XENDIT_NOTIFICATION_JWKS_URL', 'https://tpi-assets.xendit.co/keys/jwk.json');