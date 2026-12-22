function csrfToken() {
  if (window.__CSRF__) return window.__CSRF__;
  const field = document.querySelector('input[name="csrf_token"]');
  return field ? field.value : '';
}

function b64urlToBytes(value) {
  const padded = value.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((value.length + 3) % 4);
  const raw = atob(padded);
  const out = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; i += 1) out[i] = raw.charCodeAt(i);
  return out;
}

function bytesToB64url(buffer) {
  const bytes = new Uint8Array(buffer);
  let raw = '';
  for (let i = 0; i < bytes.length; i += 1) raw += String.fromCharCode(bytes[i]);
  return btoa(raw).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

async function getJson(action) {
  const res = await fetch(`api.php?action=${action}`, { credentials: 'same-origin' });
  return res.json();
}

async function postForm(action, fields) {
  const body = new URLSearchParams(fields);
  const res = await fetch(`api.php?action=${action}`, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'X-CSRF-Token': csrfToken() },
    body,
  });
  return { status: res.status, data: await res.json() };
}

function showError(el, message) {
  if (!el) return;
  el.hidden = !message;
  el.textContent = message || '';
}

async function loginWithPasskey() {
  const errorEl = document.getElementById('passkey-login-error');
  showError(errorEl, '');
  try {
    const options = await getJson('passkey_login_options');
    if (!options.ok) throw new Error(options.message || 'Could not start passkey sign-in');
    const cred = await navigator.credentials.get({
      publicKey: {
        challenge: b64urlToBytes(options.challenge),
        rpId: options.rpId,
        allowCredentials: (options.allowCredentials || []).map((row) => ({
          type: 'public-key',
          id: b64urlToBytes(row.id),
        })),
        userVerification: options.userVerification || 'preferred',
        timeout: options.timeout || 60000,
      },
    });
    if (!cred) throw new Error('Passkey sign-in was cancelled');
    const result = await postForm('passkey_login', {
      id: bytesToB64url(cred.rawId),
      clientDataJSON: bytesToB64url(cred.response.clientDataJSON),
      authenticatorData: bytesToB64url(cred.response.authenticatorData),
      signature: bytesToB64url(cred.response.signature),
    });
    if (!result.data.ok) throw new Error(result.data.message || 'Passkey sign-in failed');
    window.location.href = 'index.php';
  } catch (err) {
    showError(errorEl, err && err.message ? err.message : 'Passkey sign-in failed');
  }
}

function renderPasskeys(rows) {
  const list = document.getElementById('passkey-list');
  if (!list) return;
  list.replaceChildren();
  if (!rows.length) {
    const empty = document.createElement('li');
    empty.textContent = 'No passkeys yet.';
    list.append(empty);
    return;
  }
  for (const row of rows) {
    const item = document.createElement('li');
    item.textContent = `${row.name} `;
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-sm';
    remove.textContent = 'Remove';
    remove.addEventListener('click', async () => {
      const errorEl = document.getElementById('passkey-settings-error');
      const result = await postForm('passkey_remove', { id: row.id });
      if (!result.data.ok) {
        showError(errorEl, result.data.message || 'Could not remove that passkey');
        return;
      }
      renderPasskeys(result.data.passkeys || []);
    });
    item.append(remove);
    list.append(item);
  }
}

async function loadPasskeys() {
  const box = document.getElementById('passkey-settings');
  if (!box) return;
  const data = await getJson('passkey_list');
  const add = document.getElementById('passkey-add-btn');
  if (!data.ok) return;
  if (!data.available && add) add.disabled = true;
  renderPasskeys(data.passkeys || []);
}

async function addPasskey() {
  const errorEl = document.getElementById('passkey-settings-error');
  showError(errorEl, '');
  try {
    const options = await getJson('passkey_register_options');
    if (!options.ok) throw new Error(options.message || 'Could not start passkey registration');
    const cred = await navigator.credentials.create({
      publicKey: {
        challenge: b64urlToBytes(options.challenge),
        rp: options.rp,
        user: {
          id: b64urlToBytes(options.user.id),
          name: options.user.name,
          displayName: options.user.displayName,
        },
        pubKeyCredParams: options.pubKeyCredParams,
        excludeCredentials: (options.excludeCredentials || []).map((row) => ({
          type: 'public-key',
          id: b64urlToBytes(row.id),
        })),
        authenticatorSelection: options.authenticatorSelection,
        attestation: options.attestation || 'none',
        timeout: options.timeout || 60000,
      },
    });
    if (!cred) throw new Error('Passkey registration was cancelled');
    const name = document.getElementById('passkey-name');
    const result = await postForm('passkey_register', {
      name: name ? name.value : '',
      clientDataJSON: bytesToB64url(cred.response.clientDataJSON),
      attestationObject: bytesToB64url(cred.response.attestationObject),
    });
    if (!result.data.ok) throw new Error(result.data.message || 'Could not save that passkey');
    if (name) name.value = '';
    renderPasskeys(result.data.passkeys || []);
  } catch (err) {
    showError(errorEl, err && err.message ? err.message : 'Could not add that passkey');
  }
}

const loginBtn = document.getElementById('passkey-login-btn');
if (loginBtn) loginBtn.addEventListener('click', loginWithPasskey);

const addBtn = document.getElementById('passkey-add-btn');
if (addBtn) {
  addBtn.addEventListener('click', addPasskey);
  loadPasskeys();
}
