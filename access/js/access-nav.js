/* Navigation config for the admin console: every tab's group, friendly name,
 * icon and one-line description, in one place. Change a label here and the
 * sidebar, breadcrumb, page header, command palette and permission names all
 * follow.
 *
 * This only names tabs; it never decides who sees one. The sidebar is built
 * from the tabs /api/access/boot returns for the signed-in user, which the
 * server has already filtered by permission. A tab this file does not know
 * still shows, under "Other tables", by its own name.
 *
 * Keys: a static tab's key ('activity_log'), or a table's name in lower case.
 */
(function () {
  'use strict';

  var GROUPS = [
    { id: 'overview', label: 'Overview' },
    { id: 'security', label: 'Security' },
    { id: 'vehicles', label: 'Vehicles' },
    { id: 'plugs', label: 'Plugs & Parts' },
    { id: 'reference', label: 'Reference data' },
    { id: 'system', label: 'System' },
    { id: 'other', label: 'Other tables' }
  ];

  var NAV = {
    dashboard:                       { group: 'overview', label: 'Dashboard', icon: 'dashboard', desc: 'Users, activity, backups and the database at a glance.' },
    activity_log:                    { group: 'overview', label: 'Activity Log', icon: 'activity', desc: 'Every sign-in, change, export and backup, newest first.' },
    notifications:                   { group: 'overview', label: 'Notifications', icon: 'bell', desc: 'Send a message to everyone or one user, and see every message sent.' },
    security:                        { group: 'security', label: 'Security', icon: 'shield-alert', desc: 'Attacks and blocked requests as they happen, IP bans, the guards and the file check.' },

    '5_priv_users':                  { group: 'security', label: 'Users', icon: 'users', desc: 'Accounts that can sign in to either console.' },
    '5_priv_roles':                  { group: 'security', label: 'Roles', icon: 'badge', desc: 'The roles accounts are given.' },
    permissions:                     { group: 'security', label: 'Permissions & Roles', icon: 'shield', desc: 'What each role, or one account, can open.' },
    '5_priv_admin_permissions':      { group: 'security', label: 'Admin Permissions', icon: 'key', desc: 'Stored role permissions (one row per role and tab).' },
    '5_priv_admin_user_permissions': { group: 'security', label: 'User Permissions', icon: 'key', desc: 'Stored per-account overrides of the role.' },
    '5_priv_admin_activity_log':     { group: 'security', label: 'Admin Activity Log', icon: 'list', desc: 'The raw activity log table.' },
    '5_priv_system_events':          { group: 'security', label: 'System Events', icon: 'bell', desc: 'Events the system has raised.' },

    '3v_vehiclemodels':              { group: 'vehicles', label: 'Vehicle Models', icon: 'car', desc: 'Makes and models with their codes.' },
    '5_vdetails':                    { group: 'vehicles', label: 'Vehicle Details', icon: 'gauge', desc: 'Vehicle detail lookups.' },
    '5_vehiclebodytype':             { group: 'vehicles', label: 'Body Types', icon: 'body', desc: 'Body styles a vehicle can have.' },
    '1v_vehiclefueltypes':           { group: 'vehicles', label: 'Fuel Types', icon: 'fuel', desc: 'Fuel types a vehicle can use.' },
    '1v_enginelayouts':              { group: 'vehicles', label: 'Engine Layouts', icon: 'engine', desc: 'Engine layouts and their cylinder counts.' },
    '5_engine':                      { group: 'vehicles', label: 'Engines', icon: 'engine', desc: 'Engines with displacement and layout.' },
    '3v_mayt':                       { group: 'vehicles', label: 'MAYT', icon: 'calendar', desc: 'Serial ranges by model year.' },
    '3v_supplementary':              { group: 'vehicles', label: 'Supplementary', icon: 'layers', desc: 'Vehicle records by VIN and VFAM.' },
    vehicleprices:                   { group: 'vehicles', label: 'Vehicle Prices', icon: 'tag', desc: 'Trims and prices by VFAM.' },
    '5_vin_process_tracking':        { group: 'vehicles', label: 'VIN Process Tracking', icon: 'list', desc: 'Incomplete VINs: Plug / Duty needed, done and when, staff, complaints.' },

    '3p_plugmaster':                 { group: 'plugs', label: 'Plug Master', icon: 'plug', desc: 'Plug records by vehicle.' },
    plug_master:                     { group: 'plugs', label: 'Plug Master (old)', icon: 'plug', desc: 'The earlier plug master table.' },
    '5_plugdetails':                 { group: 'plugs', label: 'Plug Details', icon: 'plug', desc: 'Plug part details by OEM number.' },
    '3p_priceshistory':               { group: 'plugs', label: 'Price History', icon: 'trending', desc: 'Plug prices over time.' },
    '5v_supplier':                   { group: 'plugs', label: 'Suppliers', icon: 'truck', desc: 'Suppliers Plug Master picks from.' },
    oems:                            { group: 'plugs', label: 'OEMS', icon: 'plug', desc: 'OEM numbers with their NGK and Denso OEM plugs (Stage 2 Lookup Types).' },

    '5_m_countries':                 { group: 'reference', label: 'Countries', icon: 'globe', desc: 'Countries and their WMI codes.' },
    currencies:                      { group: 'reference', label: 'Currencies', icon: 'coins', desc: 'Currencies prices are given in.' },
    category:                        { group: 'reference', label: 'Categories', icon: 'folder', desc: 'Vehicle categories.' },
    catrela:                         { group: 'reference', label: 'Category Relations', icon: 'link', desc: 'How categories relate.' },
    plugdetails:                     { group: 'reference', label: 'plugdetails', icon: 'layers', desc: 'Plug lines by VIN, VFAM and OEM number (Famline until 2026-11-24).' },
    prefixes:                        { group: 'reference', label: 'Prefixes', icon: 'hash', desc: 'VIN prefixes and what they fill in.' },
    apref:                           { group: 'reference', label: 'Application References', icon: 'book', desc: 'Cross Ref No to brand and part (apref).' },

    interfaces:                      { group: 'system', label: 'Interface Manager', icon: 'layers', desc: 'Interfaces, Backup Manager, Scheduler Manager and Monitoring: password ZIP backups, schedules, cleanups and restore.', keywords: 'backup backups scheduler schedule monitoring restore zip storage' },
    '5_priv_app_settings':           { group: 'system', label: 'App Settings', icon: 'sliders', desc: 'System-wide settings.' }
  };

  function keyOf(tabKey) {
    var k = String(tabKey || '');
    return (k.indexOf('db_table:') === 0 ? k.slice(9) : k).toLowerCase();
  }

  /** {label, group, groupLabel, icon, desc, raw} for a tab from /api/access/boot. */
  function describe(tab) {
    var raw = tab.kind === 'table' ? String(tab.key).slice(9) : '';
    var n = NAV[keyOf(tab.key)];
    var g = n ? n.group : (tab.kind === 'table' ? 'other' : 'system');
    return {
      label: n ? n.label : (tab.label || raw || tab.key),
      group: g,
      groupLabel: (GROUPS.filter(function (x) { return x.id === g; })[0] || { label: '' }).label,
      icon: n ? n.icon : (tab.kind === 'table' ? 'table' : 'info'),
      desc: n ? n.desc : (raw ? 'Table ' + raw + '.' : ''),
      raw: raw,
      keywords: n && n.keywords ? n.keywords : ''
    };
  }

  /** A permission key in words: db_table:3V_mayt -> "MAYT table". */
  function permissionLabel(key) {
    key = String(key || '');
    if (key.indexOf('db_table:') === 0) {
      var n = NAV[keyOf(key)];
      return (n ? n.label : key.slice(9)) + ' table';
    }
    var s = NAV[key];
    return s ? s.label + ' tab' : key;
  }

  // ---- column names ------------------------------------------------------
  // Whole keys first, then words inside a key, then a plain split.
  var COLUMN = {
    id: 'ID', vin: 'VIN', vfam: 'VFAM', vlen: 'VIN length', vfamlen: 'VFAM length', vfamref: 'VFAM ref', wmi: 'WMI',
    fullname: 'Full name', username: 'Username', created_at: 'Created', updated_at: 'Updated', deleted_at: 'Deleted',
    last_login_at: 'Last sign-in', last_seen_at: 'Last seen', transactdate: 'Transaction date', transactiondate: 'Transaction date',
    makecode: 'Make code', modelcode: 'Model code', genfr: 'Gen from', gento: 'Gen to', genlen: 'Gen length',
    partgenfr: 'Part gen from', partgento: 'Part gen to', vinyear: 'VIN year', yearpos: 'Year position', seriallen: 'Serial length',
    modulesub: 'Module sub', engdesc: 'Engine description', englayout: 'Engine layout', enginelayout: 'Engine layout',
    displacementl: 'Displacement (L)', displacementcc: 'Displacement (cc)', enginehp: 'Engine HP', enginecylinders: 'Cylinders',
    numberofcylinders: 'Cylinders', fueltypeprimary: 'Fuel (primary)', fueltypesecondary: 'Fuel (secondary)',
    seatrows: 'Seat rows', weightg: 'Weight (gross)', weightn: 'Weight (net)', vtype: 'Vehicle type', vtfullname: 'Valve train',
    valvetraindesign: 'Valve train design', drivetype: 'Drive type', bodytype: 'Body type', vinprefix: 'VIN prefix',
    plantcountry: 'Plant country', plantcity: 'Plant city', plantcompanyname: 'Plant company', plantcountrycode: 'Plant country code',
    transmissionstyle: 'Transmission style', transmissiontype: 'Transmission type', transmissionspeeds: 'Gears',
    msrp: 'MSRP', ftype: 'Fuel type', oem_no: 'OEM no', oemno: 'OEM no', oemman: 'OEM maker', oem_man: 'OEM maker',
    oemmanno: 'OEM maker no', oem_man_no: 'OEM maker no', oemflag: 'OEM flag', crossrefno: 'Cross ref no', afpartno: 'AF part no',
    plugfamref: 'Plug fam ref', famref: 'Fam ref', proqty: 'Prod qty', thno: 'TH no', localref: 'Local ref',
    plug_ngk_oem: 'NGK OEM', plug_denso_oem: 'Denso OEM', spannersize: 'Spanner size', diameter_mm: 'Diameter (mm)',
    threadlength_mm: 'Thread length (mm)', threadsize: 'Thread size', tab_key: 'Tab', table_name: 'Table', record_id: 'Record',
    ip_address: 'IP address', user_agent: 'Device', user_id: 'User ID', totp_required: '2FA required', countryreference: 'WMI',
    countryofmanufaturer: 'Country of manufacture', personel: 'Personnel', datasource: 'Data source', checkable: 'Checkable'
  };
  var WORDS = { at: '', no: 'no', id: 'ID', ip: 'IP', hp: 'HP', oem: 'OEM', vin: 'VIN', ngk: 'NGK', mm: '(mm)', cc: '(cc)' };

  function columnLabel(key) {
    var k = String(key || '');
    var low = k.toLowerCase();
    if (COLUMN[low]) return COLUMN[low];
    var words = k.replace(/([a-z])([A-Z])/g, '$1 $2').split(/[_\s]+/).filter(Boolean).map(function (w) {
      var lw = w.toLowerCase();
      return Object.prototype.hasOwnProperty.call(WORDS, lw) ? WORDS[lw] : lw;
    }).filter(function (w) { return w !== ''; });
    var s = words.join(' ');
    return s ? s.charAt(0).toUpperCase() + s.slice(1) : k;
  }

  window.AccessNav = { GROUPS: GROUPS, NAV: NAV, describe: describe, permissionLabel: permissionLabel, columnLabel: columnLabel, keyOf: keyOf };
})();
