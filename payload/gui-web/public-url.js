(() => {
  const form = document.getElementById('publicUrlForm');
  if (!form) return;

  const input = document.getElementById('publicUrlInput');
  const save = document.getElementById('publicUrlSave');
  const help = document.getElementById('publicUrlHelp');
  const message = document.getElementById('publicUrlMessage');
  const test = document.getElementById('localProductionBtn');
  const normalized = value => String(value || '').trim().replace(/\/+$/, '');
  let project = '';
  let savedAddress = '';
  let saving = false;

  function sync() {
    const p = state?.selected;
    if (!p) return;
    if (project !== p.id) {
      project = p.id;
      input.value = p.publicUrl || '';
      savedAddress = input.value;
      message.textContent = '';
      delete message.dataset.kind;
    }

    // Hosting is the desktop address editor; synchronize its saved value.
    if (!saving && savedAddress !== (p.publicUrl || '')) {
      savedAddress = p.publicUrl || '';
      input.value = savedAddress;
    }
    const unchanged = !!p.publicUrl && normalized(input.value) === normalized(p.publicUrl);
    const testing = p.localProductionRunStatus === 'running';
    const canTest = unchanged && !saving && !testing && p.previewCurrent && p.buildStatus === 'success';
    input.readOnly = saving || testing;
    save.hidden = unchanged && !saving;
    save.disabled = saving || testing || p.buildStatus === 'building' || !normalized(input.value);
    save.textContent = saving ? 'Preparing and testing…' : 'Save address and test';
    test.disabled = !canTest;

    help.classList.toggle('address-changed', !unchanged);
    help.textContent = unchanged
      ? 'Website address saved.'
      : 'Enter the public HTTPS address. TWF updates the build and tests it automatically when the approved preview is unchanged.';

    if (message.dataset.kind === 'build-complete') {
      if (p.localProductionCurrent || testing || p.localProductionRunStatus === 'failed' || !unchanged) {
        message.textContent = '';
        delete message.dataset.kind;
      } else {
        message.textContent = p.previewCurrent
          ? 'Website address saved. You can now run the local test.'
          : 'Website address saved. Review the updated build in Preview, then return to Publish.';
      }
    }
  }

  form.addEventListener('submit', async event => {
    event.preventDefault();
    const p = state?.selected;
    if (!p || save.hidden || save.disabled) return;

    delete message.dataset.kind;
    let url;
    try {
      url = new URL(input.value.trim());
    } catch {
      message.textContent = 'Enter a valid public HTTPS website address.';
      input.focus();
      return;
    }
    if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash) {
      message.textContent = 'Use an HTTPS website address without a login, query or fragment.';
      input.focus();
      return;
    }

    saving = true;
    window.twfAddressSavePending = true;
    ++twfAddressEpoch;
    message.textContent = 'Saving the website address and rebuilding…';
    sync();
    try {
      const result = await api('/api.php?action=build', {
        method: 'POST',
        body: JSON.stringify({projectId: p.id, publicUrl: input.value.trim()})
      });
      if (state.selected?.id === p.id) {
        const carried = result.previewRetained && window.TwfAddressPreview?.carry(p.id, result.previousBuildToken, result.buildToken);
        if (carried) {
          message.textContent = 'Website address saved. Running the local production test…';
          await api('/api.php?action=local-production', {
            method: 'POST',
            body: JSON.stringify({projectId: p.id, buildToken: result.buildToken})
          });
          message.textContent = 'Website address saved and local production test passed.';
        } else {
          message.dataset.kind = 'build-complete';
          message.textContent = 'Website address saved and build completed. Review the changed website in Preview.';
        }
      }
    } catch (error) {
      if (state.selected?.id === p.id) {
        message.textContent = error.message || 'Could not save the website address and update the build.';
      }
    } finally {
      ++twfAddressEpoch;
      try { await refresh(true); } finally {
        window.twfAddressSavePending = false;
        saving = false;
        window.TwfAddressPreview?.settled(p.id);
        sync();
      }
    }
  });

  const previousRender = render;
  render = function (data) {
    previousRender(data);
    sync();
  };
  input.addEventListener('input', sync);
  sync();
})();
