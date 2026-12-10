<?php

declare(strict_types=1);

require_once __DIR__ . '/core/SecurityHeaders.php';
require_once __DIR__ . '/core/ThreatGuard.php';
require_once __DIR__ . '/core/SessionFiles.php';

// Behind Cloudflare (BEHIND_CLOUDFLARE=1 in core/.env, off by default): the
// visitor's own address and HTTPS, before anything reads them - the session
// cookie's Secure flag below included. Nothing happens otherwise.
ThreatGuard::applyClientIp();

// Secure on HTTPS; strict mode refuses a session id the server never issued
// (session fixation). One cookie for both consoles: the admin console also
// calls /api/account, /api/vin and the event stream, which a separate
// /access cookie would sign out (2026-12-07).
//
// Its own cookie name and its own session folder (2026-12-07): with PHP's
// defaults (PHPSESSID, the account-wide session folder) ATL shared both with
// every other PHP site on the same hosting account - one site's cookie or
// session clean-up could sign the other's users out or mix their sessions.
// storage/sessions is refused by Apache (storage/.htaccess); if it cannot be
// made writable, PHP's own folder is used as before.
$atlSessDir = __DIR__ . '/storage/sessions';
if (!is_dir($atlSessDir)) {
    @mkdir($atlSessDir, 0700, true);
}
$atlSessOpts = [];
if (is_dir($atlSessDir) && is_writable($atlSessDir)) {
    $atlSessOpts = [
        'save_path'          => $atlSessDir,
        // Some hosts turn PHP's clean-up off and clear only their own folder.
        'gc_probability'     => 1,
        'gc_divisor'         => 100,
    ];
}
session_name('ATLSESSID');
// The cookie goes to ATL's own folder only (/quickfix on the live host), not
// to the main site sharing the domain.
$atlSessOpts['cookie_path'] = (rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/')) . '/';
// Signed in for SessionFiles::DAYS days, the browser closed or not (2026-12-10).
session_start($atlSessOpts + [
    'gc_maxlifetime'   => SessionFiles::LIFETIME,
    'cookie_lifetime'  => SessionFiles::LIFETIME,
    'cookie_httponly'  => true,
    'cookie_samesite'  => 'Lax',
    'cookie_secure'    => SecurityHeaders::isHttps(),
    'use_strict_mode'  => true,
    'use_only_cookies' => true,
]);
if (isset($atlSessOpts['save_path']) && random_int(1, 200) === 1) {
    SessionFiles::dropGuests($atlSessDir);
}

// No PHP error text in a page on a live host, whatever php.ini says.
if (!SecurityHeaders::isLocal()) {
    ini_set('display_errors', '0');
}
SecurityHeaders::send();

// A new zip uploaded: the server's old compiled PHP and stored pages dropped,
// once (core/DeployRefresh.php).
require_once __DIR__ . '/core/DeployRefresh.php';
DeployRefresh::run();

// Base path this app is served from, e.g. "/task" — empty string if served at domain root.
define('APP_BASE_PATH', rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/'));

require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/VinLookupController.php';
require_once __DIR__ . '/controllers/EventStreamController.php';
require_once __DIR__ . '/controllers/TrimController.php';
require_once __DIR__ . '/controllers/PlugMasterController.php';
require_once __DIR__ . '/controllers/MaytController.php';
require_once __DIR__ . '/controllers/IncompleteVinController.php';
require_once __DIR__ . '/controllers/DataSheetController.php';
require_once __DIR__ . '/controllers/ActivityController.php';
require_once __DIR__ . '/controllers/AccountController.php';
require_once __DIR__ . '/controllers/NotificationController.php';
require_once __DIR__ . '/controllers/VehicleController.php';
require_once __DIR__ . '/access/controllers/AccessController.php';
require_once __DIR__ . '/access/controllers/AccessTableController.php';
require_once __DIR__ . '/access/controllers/AccessPermissionController.php';
require_once __DIR__ . '/access/controllers/AccessBackupController.php';
require_once __DIR__ . '/access/controllers/AccessActivityController.php';
require_once __DIR__ . '/access/controllers/AccessNotificationController.php';
require_once __DIR__ . '/access/controllers/AccessSchemaController.php';
require_once __DIR__ . '/access/controllers/AccessSecurityController.php';
require_once __DIR__ . '/access/controllers/AccessInterfaceController.php';
require_once __DIR__ . '/core/Debug.php';
require_once __DIR__ . '/core/InputPolicy.php';
require_once __DIR__ . '/core/ThreatGuard.php';
require_once __DIR__ . '/access/models/StepUp.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

if (APP_BASE_PATH !== '' && str_starts_with($requestPath, APP_BASE_PATH)) {
    $requestPath = substr($requestPath, strlen(APP_BASE_PATH));
}

// Strip leading /index.php if directly accessed or in subpath
if (str_starts_with($requestPath, '/index.php')) {
    $requestPath = substr($requestPath, strlen('/index.php'));
}

$route = '/' . trim($requestPath, '/');

// Bans, trap URLs, scanner User-Agents and rate limits, before anything
// else runs (core/ThreatGuard.php; the Security page sets its mode).
ThreatGuard::inspect($route);

// API calls answer in JSON even when PHP fails outright, and with
// APP_DEBUG=1 (core/.env) carry the real error for the browser console —
// see core/Debug.php.
if (str_starts_with($route, '/api/')) {
    Debug::registerApiHandlers();
    // Every value of every API request checked against its field's format
    // before anything else runs - refused (422) and logged when it does not
    // fit (core/InputPolicy.php, doc/INPUT_VALIDATION_RULES.md).
    InputPolicy::guardRequest($route);
}

// Data APIs give up the session lock once the account check passes, so a
// tab's parallel requests are not queued one behind another, and refuse a
// write that lacks the CSRF header — see AppGuard::releaseSessionAfterAuth()
// and AppGuard::requireCsrfOnWrite().
foreach (['/api/vin/', '/api/trim/', '/api/prefixes/', '/api/supplementary/', '/api/catego/', '/api/activity/', '/api/vehicle/', '/api/plugmaster/', '/api/mayt/', '/api/incomplete/', '/api/sheet/', '/api/notifications/', '/api/vehicles'] as $dataApi) {
    if (str_starts_with($route, $dataApi)) {
        AppGuard::releaseSessionAfterAuth();
        AppGuard::requireCsrfOnWrite();
        break;
    }
}

// The admin console's optional network restriction (ACCESS_IP_ALLOWLIST in
// core/.env) — every page and endpoint under it, before any of them runs.
if ($route === '/access' || str_starts_with($route, '/access/') || str_starts_with($route, '/api/access/')) {
    AccessGuard::enforceIpAllowlist(str_starts_with($route, '/api/'));
}

// The password or a 2FA code again before backups, exports, user,
// permission and settings changes (access/models/StepUp.php).
StepUp::guard($route);

// Silent backups (2026-12-09): after a save has been answered, a due
// backup schedule is carried on in the background (access/models/BackupTrigger.php).
require_once __DIR__ . '/access/models/BackupTrigger.php';
BackupTrigger::watch($route);

// REST: /api/vehicles, /api/vehicles/{id}, /api/vehicles/{id}/plugs|mayt
// (controllers/VehicleController.php).
if ($route === '/api/vehicles' || str_starts_with($route, '/api/vehicles/')) {
    (new VehicleController())->dispatch(trim(substr($route, strlen('/api/vehicles')), '/'));
}

switch ($route) {
    case '/':
    case '/login':
        (new AuthController())->showLogin();
        break;

    case '/login/verify':
        (new AuthController())->verifySecondFactor();
        break;

    case '/dashboard':
        (new AuthController())->dashboard();
        break;

    // The console's settings for this session, loaded by the page with
    // <script src> (core/PageScript.php).
    case '/app-config.js':
        (new AuthController())->consoleConfigScript();
        break;

    case '/access/config.js':
        (new AccessController())->consoleConfigScript();
        break;

    case '/logout':
        (new AuthController())->logout();
        break;

    case '/api/vin/resolve':
        (new VinLookupController())->resolve();
        break;

    case '/api/vin/module-sub':
        (new VinLookupController())->resolveModuleSub();
        break;

    case '/api/vin/modules':
        (new VinLookupController())->modules();
        break;

    case '/api/vin/module-subs':
        (new VinLookupController())->moduleSubs();
        break;

    case '/api/vin/vfam-rules':
        (new VinLookupController())->vfamRules();
        break;

    case '/api/vin/makes':
        (new VinLookupController())->makes();
        break;

    case '/api/vin/models':
        (new VinLookupController())->models();
        break;

    case '/api/vin/make-lookup':
        (new VinLookupController())->makeLookup();
        break;

    case '/api/vin/auto-fields':
        (new VinLookupController())->autoFields();
        break;

    case '/api/vin/engines':
        (new VinLookupController())->engines();
        break;

    case '/api/vin/engine-displacement':
        (new VinLookupController())->engineDisplacement();
        break;

    case '/api/vin/fueltypes':
        (new VinLookupController())->fuelTypes();
        break;

    case '/api/vin/enginelayouts':
        (new VinLookupController())->engineLayouts();
        break;

    case '/api/vin/cylinders-by-layout':
        (new VinLookupController())->cylindersByLayout();
        break;

    case '/api/vin/bodytypes':
        (new VinLookupController())->bodyTypes();
        break;

    case '/api/vin/currencies':
        (new VinLookupController())->currencies();
        break;

    case '/api/vin/country':
        (new VinLookupController())->country();
        break;

    case '/api/catego/cats':
        (new VinLookupController())->categoCats();
        break;

    case '/api/catego/types':
        (new VinLookupController())->categoTypes();
        break;

    case '/api/catego/ftypes':
        (new VinLookupController())->categoFtypes();
        break;

    case '/api/catego/ftype-by-description':
        (new VinLookupController())->categoFtypeByDescription();
        break;

    case '/api/vin/supp-by-vin':
        (new VinLookupController())->suppByVin();
        break;

    case '/api/vin/list':
        (new VinLookupController())->vins();
        break;

    case '/api/vin/save':
    case '/api/supplementary/save':
    case '/api/vehicle/save':
        (new VinLookupController())->save();
        break;

    case '/api/vin/search-records':
        (new VinLookupController())->searchRecords();
        break;

    case '/api/vin/vfam-records':
        (new VinLookupController())->vfamRecords();
        break;

    case '/api/vin/supp-by-id':
        (new VinLookupController())->suppById();
        break;

    case '/api/vin/supp-by-ids':
        (new VinLookupController())->suppByIds();
        break;

    case '/api/vin/supp-at-ref':
        (new VinLookupController())->suppAtRef();
        break;

    case '/api/vin/supp-all':
        (new VinLookupController())->suppAll();
        break;

    case '/api/vin/duplicate':
        (new VinLookupController())->duplicate();
        break;

    case '/api/vin/update':
        (new VinLookupController())->update();
        break;

    case '/api/prefixes/search':
        (new VinLookupController())->searchPrefixes();
        break;

    case '/api/prefixes/by-id':
        (new VinLookupController())->prefixById();
        break;

    case '/api/prefixes/suggest':
        (new VinLookupController())->prefixSuggest();
        break;

    case '/api/prefixes/update':
        (new VinLookupController())->updatePrefix();
        break;

    case '/api/prefixes/delete':
        (new VinLookupController())->deletePrefix();
        break;

    case '/api/prefixes/create':
        (new VinLookupController())->createPrefix();
        break;

    case '/api/plugmaster/vin-matches':
        (new PlugMasterController())->vinMatches();
        break;
    case '/api/plugmaster/vin-year':
        (new PlugMasterController())->vinYear();
        break;

    case '/api/plugmaster/vin-exists':
        (new PlugMasterController())->vinExists();
        break;

    case '/api/plugmaster/records':
        (new PlugMasterController())->records();
        break;

    case '/api/plugmaster/oem-search':
        (new PlugMasterController())->oemSearch();
        break;

    case '/api/plugmaster/famline':
        (new PlugMasterController())->famline();
        break;

    case '/api/plugmaster/famline-search':
        (new PlugMasterController())->famlineSearch();
        break;

    case '/api/plugmaster/oem-lookup':
        (new PlugMasterController())->oemLookup();
        break;

    case '/api/plugmaster/autoplus':
        (new PlugMasterController())->autoplus();
        break;

    case '/api/plugmaster/price':
        (new PlugMasterController())->price();
        break;

    case '/api/plugmaster/supplier-search':
        (new PlugMasterController())->supplierSearch();
        break;

    case '/api/plugmaster/sync-preview':
        (new PlugMasterController())->syncPreview();
        break;

    case '/api/plugmaster/supp-changes':
        (new PlugMasterController())->suppChanges();
        break;

    case '/api/plugmaster/take-supplementary':
        (new PlugMasterController())->takeSupplementary();
        break;

    case '/api/plugmaster/save-stage':
        (new PlugMasterController())->saveStage();
        break;

    case '/api/plugmaster/parts':
        (new PlugMasterController())->parts();
        break;

    case '/api/plugmaster/part':
        (new PlugMasterController())->part();
        break;

    case '/api/plugmaster/search':
        (new PlugMasterController())->search();
        break;

    case '/api/plugmaster/by-id':
        (new PlugMasterController())->byId();
        break;

    case '/api/plugmaster/by-ids':
        (new PlugMasterController())->byIds();
        break;

    case '/api/plugmaster/save':
        (new PlugMasterController())->save();
        break;

    case '/api/plugmaster/update':
        (new PlugMasterController())->update();
        break;

    case '/api/plugmaster/delete':
        (new PlugMasterController())->delete();
        break;

    case '/api/prefixes/import':
    case '/api/supplementary/import':
        (new VinLookupController())->importSupplementary();
        break;

    case '/api/vin/delete':
        (new VinLookupController())->delete();
        break;

    case '/api/mayt/search':
        (new MaytController())->search();
        break;

    case '/api/mayt/existing':
        (new MaytController())->existing();
        break;

    case '/api/mayt/by-id':
        (new MaytController())->byId();
        break;

    case '/api/mayt/save':
        (new MaytController())->save();
        break;

    case '/api/mayt/update':
        (new MaytController())->update();
        break;

    case '/api/mayt/add-line':
        (new MaytController())->addLine();
        break;

    case '/api/mayt/duplicate':
        (new MaytController())->duplicate();
        break;

    case '/api/mayt/delete':
        (new MaytController())->delete();
        break;

    case '/api/mayt/supp-changes':
        (new MaytController())->suppChanges();
        break;

    case '/api/mayt/take-supplementary':
        (new MaytController())->takeSupplementary();
        break;

    case '/api/incomplete/search':
        (new IncompleteVinController())->search();
        break;

    case '/api/incomplete/save':
        (new IncompleteVinController())->save();
        break;

    case '/api/incomplete/update':
        (new IncompleteVinController())->update();
        break;

    case '/api/incomplete/delete':
        (new IncompleteVinController())->delete();
        break;

    case '/api/incomplete/restore':
        (new IncompleteVinController())->restore();
        break;

    // plugdetails and Apref (user, 2026-11-20): ?sheet=famline | apref.
    case '/api/sheet/columns':
        (new DataSheetController())->columns();
        break;

    case '/api/sheet/add':
        (new DataSheetController())->add();
        break;

    case '/api/sheet/fill':
        (new DataSheetController())->fill();
        break;

    case '/api/sheet/choices':
        (new DataSheetController())->choices();
        break;

    case '/api/sheet/supp-changes':
        (new DataSheetController())->suppChanges();
        break;

    case '/api/sheet/search':
        (new DataSheetController())->search();
        break;

    case '/api/sheet/find':
        (new DataSheetController())->find();
        break;

    case '/api/sheet/all':
        (new DataSheetController())->all();
        break;

    case '/api/sheet/update':
        (new DataSheetController())->update();
        break;

    case '/api/sheet/delete':
        (new DataSheetController())->delete();
        break;

    case '/api/trim/save':
        (new TrimController())->save();
        break;

    case '/api/trim/create-years':
        (new TrimController())->createYears();
        break;

    case '/api/trim/year-span':
        (new TrimController())->yearSpan();
        break;

    case '/api/trim/replicate':
        (new TrimController())->replicate();
        break;

    // A record's year range changed (2026-11-18): how its years stand, and
    // trims for the years that have none.
    case '/api/trim/range-state':
        (new TrimController())->rangeState();
        break;

    case '/api/trim/range-years':
        (new TrimController())->rangeYears();
        break;

    case '/api/trim/supp-changes':
        (new TrimController())->suppChanges();
        break;

    case '/api/trim/take-supplementary':
        (new TrimController())->takeSupplementary();
        break;

    case '/api/trim/existing':
        (new TrimController())->existing();
        break;

    case '/api/trim/lookup':
        (new TrimController())->lookup();
        break;

    case '/api/trim/list':
        (new TrimController())->listRows();
        break;

    case '/api/trim/all':
        (new TrimController())->all();
        break;

    case '/api/trim/refs':
        (new TrimController())->refs();
        break;

    case '/api/trim/update':
        (new TrimController())->updateRows();
        break;

    case '/api/activity/mine':
        (new ActivityController())->mine();
        break;

    case '/api/account/change-password':
        (new AccountController())->changePassword();
        break;

    // Which account tools this user has now: Account Security, Reset
    // Password (kept, due, or opened for a time), sending notifications.
    case '/api/account/features':
        (new AccountController())->features();
        break;

    // A value the browser refused before sending, for the log (js/input-policy.js).
    case '/api/account/input-rejected':
        (new AccountController())->inputRejected();
        break;

    // The bell: read, mark read; send and see what was sent (app_feature:notify_send).
    case '/api/notifications/list':
        (new NotificationController())->list();
        break;

    case '/api/notifications/read':
        (new NotificationController())->markRead();
        break;

    case '/api/notifications/recipients':
        (new NotificationController())->recipients();
        break;

    case '/api/notifications/send':
        (new NotificationController())->send();
        break;

    case '/api/notifications/sent':
        (new NotificationController())->sent();
        break;

    // The signed-in user's own full name and username (the admin console's account menu, 2026-11-20).
    case '/api/account/profile':
        (new AccountController())->updateProfile();
        break;

    case '/api/account/revoke-other-sessions':
        (new AccountController())->revokeOtherSessions();
        break;

    case '/api/account/sessions':
        (new AccountController())->sessions();
        break;

    case '/api/account/sessions/revoke':
        (new AccountController())->revokeSession();
        break;

    case '/api/account/2fa/status':
        (new AccountController())->twoFactorStatus();
        break;

    case '/api/account/2fa/setup':
        (new AccountController())->twoFactorSetup();
        break;

    case '/api/account/2fa/enable':
        (new AccountController())->twoFactorEnable();
        break;

    case '/api/account/2fa/recovery-codes':
        (new AccountController())->twoFactorRecoveryCodes();
        break;

    case '/api/account/2fa/disable':
        (new AccountController())->twoFactorDisable();
        break;

    case '/api/events/stream':
    case '/api/sse':
        (new EventStreamController())->stream();
        break;

    case '/access':
    case '/access/login':
        (new AccessController())->showLogin();
        break;

    case '/access/console':
        (new AccessController())->dashboard();
        break;

    case '/access/logout':
        (new AccessController())->logout();
        break;

    case '/api/access/boot':
        (new AccessController())->boot();
        break;

    case '/api/access/tables/rows':
        (new AccessTableController())->rows();
        break;

    case '/api/access/tables/add-row':
        (new AccessTableController())->addRow();
        break;

    case '/api/access/tables/update-row':
        (new AccessTableController())->updateRow();
        break;

    case '/api/access/tables/delete-row':
        (new AccessTableController())->deleteRow();
        break;

    case '/api/access/tables/export-csv':
        (new AccessTableController())->exportCsv();
        break;

    case '/api/access/backup/delete':
        (new AccessBackupController())->delete();
        break;

    case '/api/access/permissions/list':
        (new AccessPermissionController())->list();
        break;

    case '/api/access/permissions/users':
        (new AccessPermissionController())->users();
        break;

    case '/api/access/permissions/users-template':
        (new AccessPermissionController())->usersTemplate();
        break;

    case '/api/access/permissions/users-drafts':
        (new AccessPermissionController())->usersDrafts();
        break;

    case '/api/access/permissions/users-open':
        (new AccessPermissionController())->usersOpen();
        break;

    case '/api/access/permissions/users-upload':
        (new AccessPermissionController())->usersUpload();
        break;

    case '/api/access/permissions/users-save':
        (new AccessPermissionController())->usersSave();
        break;

    case '/api/access/permissions/users-clear':
        (new AccessPermissionController())->usersClear();
        break;

    case '/api/access/permissions/users-import':
        (new AccessPermissionController())->usersImport();
        break;

    case '/api/access/permissions/users-add':
        (new AccessPermissionController())->usersAdd();
        break;

    case '/api/access/permissions/users-edit':
        (new AccessPermissionController())->usersEdit();
        break;

    case '/api/access/permissions/update-user':
        (new AccessPermissionController())->updateUser();
        break;

    case '/api/access/permissions/set-user-status':
        (new AccessPermissionController())->setUserStatus();
        break;

    case '/api/access/settings/get':
        (new AccessPermissionController())->getSettings();
        break;

    case '/api/access/settings/update':
        (new AccessPermissionController())->updateSettings();
        break;

    case '/api/access/settings/password-policy':
        (new AccessPermissionController())->savePasswordPolicy();
        break;

    case '/api/access/permissions/require-password-change':
        (new AccessPermissionController())->requirePasswordChange();
        break;

    // Opens (or closes) Reset Password for one user for so many minutes.
    case '/api/access/permissions/password-window':
        (new AccessPermissionController())->passwordWindow();
        break;

    case '/api/access/permissions/update':
        (new AccessPermissionController())->update();
        break;

    case '/api/access/permissions/clear-user-override':
        (new AccessPermissionController())->clearUserOverride();
        break;

    case '/api/access/permissions/save-user':
        (new AccessPermissionController())->saveUser();
        break;

    case '/api/access/permissions/set-role':
        (new AccessPermissionController())->setRole();
        break;

    case '/api/access/permissions/reset-password':
        (new AccessPermissionController())->resetPassword();
        break;

    case '/api/access/permissions/revoke-sessions':
        (new AccessPermissionController())->revokeSessions();
        break;

    case '/api/access/permissions/user-sessions':
        (new AccessPermissionController())->userSessions();
        break;

    case '/api/access/permissions/set-2fa':
        (new AccessPermissionController())->setTwoFactor();
        break;

    case '/api/access/backup/run':
        (new AccessBackupController())->run();
        break;

    case '/api/access/backup/start':
        (new AccessBackupController())->start();
        break;

    case '/api/access/backup/step':
        (new AccessBackupController())->step();
        break;

    case '/api/access/backup/cancel':
        (new AccessBackupController())->cancel();
        break;

    case '/api/access/backup/schedules':
        (new AccessBackupController())->schedules();
        break;

    case '/api/access/backup/schedule-save':
        (new AccessBackupController())->scheduleSave();
        break;

    case '/api/access/backup/schedule-delete':
        (new AccessBackupController())->scheduleDelete();
        break;

    case '/api/access/backup/list':
        (new AccessBackupController())->list();
        break;

    // Monitoring and restore (2026-12-09)
    case '/api/access/backup/monitor':
        (new AccessBackupController())->monitor();
        break;

    case '/api/access/backup/restore-upload':
    case '/api/access/backup/restore-inspect':
    case '/api/access/backup/restore':
    case '/api/access/backup/restore-undo':
    case '/api/access/backup/restore-purge':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            exit;
        }
        (new AccessBackupController())->restoreAction(substr($route, strlen('/api/access/backup/')));
        break;

    case '/api/access/backup/download':
        (new AccessBackupController())->download();
        break;

    case '/api/access/activity/list':
        (new AccessActivityController())->list();
        break;

    // The admin console's Notifications page: send to everyone or one user,
    // and every message sent (access/controllers/AccessNotificationController.php).
    case '/api/access/notifications/list':
        (new AccessNotificationController())->list();
        break;

    case '/api/access/notifications/recipients':
        (new AccessNotificationController())->recipients();
        break;

    case '/api/access/notifications/send':
        (new AccessNotificationController())->send();
        break;

    case '/api/access/activity/export':
        (new AccessActivityController())->export();
        break;

    case '/api/access/schema-health/run':
        (new AccessSchemaController())->run();
        break;

    // Security (2026-12-07): the browser's reports and signals, and the admin
    // console's Security page (access/controllers/AccessSecurityController.php).
    case '/api/security/csp-report':
        AccessSecurityController::cspReport();
        break;

    case '/api/security/beacon':
        AccessSecurityController::beacon();
        break;

    case '/api/access/security/overview':
    case '/api/access/security/events':
    case '/api/access/security/events-export':
    case '/api/access/security/bans':
    case '/api/access/security/ban':
    case '/api/access/security/unban':
    case '/api/access/security/trust':
    case '/api/access/security/untrust':
    case '/api/access/security/settings':
    case '/api/access/security/integrity-run':
    case '/api/access/security/integrity-baseline':
    case '/api/access/security/recommend-policy':
    case '/api/access/security/stepup':
    case '/api/access/security/stepup-status':
        (new AccessSecurityController())->handle(substr($route, strlen('/api/access/security/')));
        break;

    // Interface Manager (2026-12-09): access/controllers/AccessInterfaceController.php.
    case '/api/access/interfaces/list':
    case '/api/access/interfaces/audit':
    case '/api/access/interfaces/preview':
    case '/api/access/interfaces/download':
    case '/api/access/interfaces/save-mapping':
    case '/api/access/interfaces/backup':
    case '/api/access/interfaces/submit':
    case '/api/access/interfaces/process':
    case '/api/access/interfaces/cancel':
    case '/api/access/interfaces/undo':
    case '/api/access/interfaces/purge':
    case '/api/access/interfaces/restore-upload':
    case '/api/access/interfaces/restore':
        (new AccessInterfaceController())->handle(substr($route, strlen('/api/access/interfaces/')));
        break;

    default:
        ThreatGuard::noteNotFound($route);
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><title>404 Not Found</title></head><body style="font-family:sans-serif;padding:40px;text-align:center;"><h2>404 — Page Not Found</h2><p><a href="' . htmlspecialchars(APP_BASE_PATH . '/', ENT_QUOTES, 'UTF-8') . '">Return to Home</a></p></body></html>';
        break;
}
