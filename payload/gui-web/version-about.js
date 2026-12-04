(() => {
 'use strict';
 const about = document.getElementById('aboutTlfDialog');
 const updates = document.getElementById('tlfUpdatesDialog');
 const aboutLink = document.getElementById('aboutTlfLink');
 const checkLink = document.getElementById('checkTlfUpdates');
 const retry = document.getElementById('tlfUpdateRetry');
 const status = document.getElementById('tlfUpdateStatus');
 const links = document.getElementById('tlfUpdateLinks');
 const download = document.getElementById('tlfUpdateDownloadLink');
 const downloadItem = document.getElementById('tlfUpdateDownloadItem');
 const notes = document.getElementById('tlfUpdateNotesLink');
 const summary = document.getElementById('tlfUpdateSummary');
 // Channels are separate: beta retains its permanent download URL.
 const UPDATE_CHANNELS = Object.freeze({
  beta: {
   feed: 'https://lucid.wideopenwindows.be/TWF/updates/latest.php',
   downloadPath: '/TWF-beta.zip'
  },
  stable: {
   feed: 'https://lucid.wideopenwindows.be/TWF/updates/stable.php',
   downloadPath: '/TWF1.0.zip'
  }
 });
 function displayVersion(local) {
  parts(local.application_version);
  const application = local.application_version.replace(/\.0$/, '');
  const revision = local.channel === 'stable' && local.release_label === 'Final release' ? '' : (local.display_revision || (local.release_revision ? 'r' + local.release_revision : ''));
  return 'TWF ' + application + (revision ? ' · ' + revision : '');
 }
 const footerVersion = document.getElementById('footerVersion');
 if (footerVersion) readJson('version.json').then(local => {
  footerVersion.textContent = displayVersion(local);
 }).catch(() => { footerVersion.textContent = 'TWF · Version unavailable'; });
 let busy = false;
 function dialogEvents(dialog, opener, closeId) {
  if (!dialog || !opener) return;
  document.getElementById(closeId).addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => opener.focus());
 }
 dialogEvents(about, aboutLink, 'aboutTlfClose');
 dialogEvents(updates, checkLink, 'tlfUpdatesClose');
 aboutLink.addEventListener('click', async () => {
  if (!about.open) about.showModal();
  const application = document.getElementById('aboutTlfApplicationVersion');
  const build = document.getElementById('aboutTlfBuildVersion');
  try {
   const local = await readJson('version.json');
   parts(local.version);
   application.textContent = displayVersion(local) + (local.channel === 'beta' ? ' beta' : '');
   build.textContent = 'Windows build ' + local.version +
    (local.desktop_runtime ? ' · Desktop runtime ' + local.desktop_runtime : '') +
    (local.release_revision ? ' · Revision ' + local.release_revision : '') +
    (local.release_label ? ' · ' + local.release_label : '');
  } catch (error) {
   build.textContent = 'Version information could not be loaded. Close and restart TWF, then try again.';
  }
 });
 function parts(value) {
  if (typeof value !== 'string' || !/^(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})$/.test(value)) throw new Error('Invalid version');
  return value.split('.').map(Number);
 }
 function compare(a, b) {
  const x = parts(a), y = parts(b);
  for (let i = 0; i < 3; i++) if (x[i] !== y[i]) return x[i] > y[i] ? 1 : -1;
  return 0;
 }
 function trustedLink(value, downloadFile, channel) {
  if (typeof value !== 'string') throw new Error('Missing release link');
  const url = new URL(value);
  if (url.protocol !== 'https:' || url.origin !== 'https://lucid.wideopenwindows.be' ||
      url.username || url.password || /%|\\/.test(url.pathname)) throw new Error('Unexpected release link');
  if (downloadFile) {
   if (url.pathname !== UPDATE_CHANNELS[channel].downloadPath) throw new Error('Unexpected download location');
  } else if (!url.pathname.startsWith('/TWF/')) {
   throw new Error('Unexpected release notes location');
  }
  if (url.search || url.hash) throw new Error('Unexpected URL parameters');
  return url.href;
 }
 function revision(value) {
  if (!Number.isSafeInteger(value) || value < 0 || value > 100000) throw new Error('Invalid release revision');
  return value;
 }
 function errorMessage(error) {
  const message = String(error && error.message || 'Unknown error');
  if (/^HTTP 404\b/.test(message)) return 'Updatefeed niet gevonden (HTTP 404). Publiceer eerst de TWF-updatefeed op de server. / Update feed not found (HTTP 404).';
  if (/^HTTP (401|403)\b/.test(message)) return 'Updateserver weigert toegang (' + message + '). Controleer de serverrechten. / Update server denied access.';
  if (/^HTTP 5\d\d\b/.test(message)) return 'Updateserver meldt een fout (' + message + '). / Update server error.';
  if (/AbortError/.test(String(error && error.name))) return 'De updatecontrole duurde te lang. Controleer de serververbinding. / Update request timed out.';
  if (/^(Invalid |Unsupported |Missing |Unexpected )/.test(message) || /JSON|SyntaxError/.test(message)) return 'Ongeldige updategegevens: ' + message + '. / Invalid update metadata.';
  return 'Updatecontrole mislukt: ' + message + '. Controleer of de updateserver bereikbaar is. / Update check failed.';
 }
 async function readJson(url, timeout = 8000) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeout);
  try {
   const response = await fetch(url, {cache: 'no-store', credentials: 'omit', redirect: 'error', signal: controller.signal});
   if (!response.ok) throw new Error('HTTP ' + response.status);
   const size = Number(response.headers.get('content-length') || 0);
   if (size > 65536) throw new Error('Metadata too large');
   const body = await response.text();
   if (body.length > 65536) throw new Error('Metadata too large');
   const data = JSON.parse(body);
   if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('Invalid metadata');
   return data;
  } finally { clearTimeout(timer); }
 }
 async function check() {
  if (busy) return;
  busy = true; retry.disabled = true;
  links.hidden = true; downloadItem.hidden = true; download.hidden = false; download.removeAttribute('href'); notes.removeAttribute('href'); summary.textContent = '';
  status.textContent = 'Checking for updates…';
  try {
   const local = await readJson('version.json');
   parts(local.version);
   const channel = local.channel;
   if (channel === 'qa') throw new Error('Public updates are disabled in this QA release.');
   if (!Object.prototype.hasOwnProperty.call(UPDATE_CHANNELS, channel)) throw new Error('Unsupported update channel');
   const data = await readJson(UPDATE_CHANNELS[channel].feed + '?t=' + Date.now());
   if (data.schema_version !== 1 || data.channel !== channel) throw new Error('Unsupported metadata');
   const result = compare(data.version, local.version) || (revision(data.release_revision) - revision(local.release_revision));
   if (result <= 0) { notes.href='release-notes.html'; notes.textContent='What’s new in this version'; links.hidden=false; downloadItem.hidden=true; status.textContent = 'TWF is up to date / TWF is bijgewerkt (Windows build ' + local.version + ' · revision ' + revision(local.release_revision) + ').'; return; }
   const downloadUrl = trustedLink(data.download_url, true, channel);
   const notesUrl = trustedLink(data.release_notes_url, false, channel);
   if (data.release_notes !== undefined && (typeof data.release_notes !== 'string' || data.release_notes.length > 16000)) throw new Error('Invalid release notes');
   status.textContent = 'TWF Windows build ' + data.version + ' · revision ' + revision(data.release_revision) + ' is available. Download the ZIP, close TWF, unzip and run the installer. Updates are never installed automatically.';
   downloadItem.hidden=false; download.href = downloadUrl; download.textContent = 'Download ' + (channel === 'beta' ? 'beta ZIP' : 'release ZIP') + ' (' + data.version + ' r' + revision(data.release_revision) + ')';
   notes.href = notesUrl; notes.textContent='Release notes'; summary.textContent = data.release_notes || '';
   links.hidden = false;
  } catch (error) {
   status.textContent = errorMessage(error);
  } finally { busy = false; retry.disabled = false; }
 }
 checkLink.addEventListener('click', () => { if (!updates.open) updates.showModal(); check(); });
 retry.addEventListener('click', check);
})();
