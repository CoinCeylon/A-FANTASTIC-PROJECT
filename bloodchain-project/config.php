<?php
// Optional local overrides (put your Blockfrost key or Midnight endpoints in config.local.php).
if (file_exists(__DIR__ . '/config.local.php')) {
  require_once __DIR__ . '/config.local.php';
}

if (!function_exists('bc_env')) {
  function bc_env(string $key, string $default = ''): string {
    $val = getenv($key);
    return ($val !== false && $val !== '') ? $val : $default;
  }
}

// Database settings (matches XAMPP defaults)
if (!defined('DB_HOST')) define('DB_HOST', bc_env('BLOODCHAIN_DB_HOST', '127.0.0.1'));
if (!defined('DB_NAME')) define('DB_NAME', bc_env('BLOODCHAIN_DB_NAME', 'bloodchain'));
if (!defined('DB_USER')) define('DB_USER', bc_env('BLOODCHAIN_DB_USER', 'root'));
if (!defined('DB_PASS')) define('DB_PASS', bc_env('BLOODCHAIN_DB_PASS', ''));

// Cardano L1 settings ('preprod', 'preview', 'mainnet', or 'demo')
if (!defined('CARDANO_NETWORK'))        define('CARDANO_NETWORK', bc_env('CARDANO_NETWORK', 'preprod'));
if (!defined('BLOCKFROST_API_KEY'))     define('BLOCKFROST_API_KEY', bc_env('BLOCKFROST_API_KEY', ''));
if (!defined('CARDANO_METADATA_LABEL')) define('CARDANO_METADATA_LABEL', 7210);

// Midnight Network ZK privacy settings ('auto', 'live', or 'demo')
if (!defined('MIDNIGHT_NETWORK'))          define('MIDNIGHT_NETWORK', bc_env('MIDNIGHT_NETWORK', 'testnet-02'));
if (!defined('MIDNIGHT_MODE'))             define('MIDNIGHT_MODE', bc_env('MIDNIGHT_MODE', 'auto'));
if (!defined('MIDNIGHT_PROOF_SERVER_URL')) define('MIDNIGHT_PROOF_SERVER_URL', bc_env('MIDNIGHT_PROOF_SERVER_URL', 'http://127.0.0.1:6300'));
if (!defined('MIDNIGHT_INDEXER_URL'))      define('MIDNIGHT_INDEXER_URL', bc_env('MIDNIGHT_INDEXER_URL', ''));
if (!defined('MIDNIGHT_CONTRACT_ADDRESS')) define('MIDNIGHT_CONTRACT_ADDRESS', bc_env('MIDNIGHT_CONTRACT_ADDRESS', ''));
