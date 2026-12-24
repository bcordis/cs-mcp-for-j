<?php

/**
 * Fixtures for the end-to-end tests, run inside the php container by run.sh
 * after Joomla and MCP for J are installed:
 *
 *   php /e2e-fixtures/seed.php
 *
 * - switches MCP for J's OAuth sign-in on;
 * - gives the Super User "admin" an authenticator (TOTP) with a known key,
 *   stored the way Joomla's MfaTable stores it, so the tests can work out
 *   the code;
 * - prints what it did as JSON.
 *
 * Only for the disposable test site: the key is public.
 */

declare(strict_types=1);

const E2E_TOTP_KEY = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

define('_JEXEC', 1);
define('JPATH_BASE', '/var/www/html/administrator');

require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Encrypt\Aes;

$config = new JConfig();
$db     = new mysqli($config->host, $config->user, $config->password, $config->db);
$p      = $config->dbprefix;
$done   = [];

// 1. OAuth sign-in on, the rest of MCP for J's options as installed.
$row    = $db->query("SELECT extension_id, params FROM {$p}extensions WHERE type='component' AND element='com_csmcpforj'")->fetch_assoc();
$params = json_decode((string) ($row['params'] ?? '{}'), true) ?: [];
$params['oauth_enabled'] = 1;
$stmt = $db->prepare("UPDATE {$p}extensions SET params=? WHERE extension_id=?");
$json = json_encode($params);
$id   = (int) $row['extension_id'];
$stmt->bind_param('si', $json, $id);
$stmt->execute();
$done['oauth_enabled'] = 1;

// 2. Joomla features that get in the way of tests (lessons from Proclaim's
//    suite): the guided tour auto-starts and redirects admin pages, the
//    update quickicons and the statistics plugin phone home from every
//    admin page.
$db->query("UPDATE {$p}extensions SET enabled = 0
	WHERE (folder = 'system' AND element IN ('guidedtours', 'stats'))
	   OR (folder = 'quickicon' AND element IN ('joomlaupdate', 'extensionupdate', 'overridecheck', 'eos', 'phpversioncheck'))");
$done['plugins_off'] = $db->affected_rows;

// 3. TOTP for admin, encrypted as Joomla\Component\Users\...\Service\Encrypt does.
$userId = (int) $db->query("SELECT id FROM {$p}users WHERE username='admin'")->fetch_row()[0];
$aes    = new Aes('cbc');
$aes->setPassword($config->secret, false);
$options = '###AES128###' . $aes->encryptString(json_encode(['key' => E2E_TOTP_KEY]), true);

$db->query("DELETE FROM {$p}user_mfa WHERE user_id={$userId}");
$stmt = $db->prepare("INSERT INTO {$p}user_mfa (user_id, title, method, `default`, options, created_on, last_used) VALUES (?, 'Verification code', 'totp', 1, ?, UTC_TIMESTAMP(), NULL)");
$stmt->bind_param('is', $userId, $options);
$stmt->execute();
$done['totp_user_id'] = $userId;

echo json_encode($done), "\n";
