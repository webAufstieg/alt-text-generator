import Modal, { Sizes } from '@typo3/backend/modal.js';

// Share guards across module URL variants (e.g. Core loader plus a relative import).
// A module-local WeakSet cannot protect against two separately evaluated copies.
const initialized = Symbol.for('autoalt.folderRestrictions.initialized');
const activeDialog = Symbol.for('autoalt.folderRestrictions.activeDialog');

const lang = (key, fallback) => window.TYPO3?.lang?.[key] || fallback;

export default function initFolderRestrictions(form) {
  const root = form.querySelector('[data-autoalt-folder-restrictions]');
  const scope = root?.querySelector('[data-folder-scope]');
  if (!scope || root[initialized]) return;
  root[initialized] = true;
  const selection = root.querySelector('[data-folder-selection]');
  const list = root.querySelector('[data-folder-list]');
  const status = root.querySelector('[data-folder-status]');
  const browse = root.querySelector('[data-folder-browse]');
  const update = () => {
    selection.hidden = scope.value !== 'selected';
    status.textContent = lang(list.children.length ? 'settings.folders.savedNotice' : 'settings.folders.empty',
      list.children.length ? 'Save settings to apply these folders.' : 'No folders selected: generation will be blocked.');
  };
  scope.addEventListener('change', update);
  list.addEventListener('click', (event) => {
    if (event.target.closest('[data-folder-remove]')) {
      event.target.closest('li').remove();
      update();
    }
  });
  browse.addEventListener('click', () => {
    if (root[activeDialog]) return;
    const modal = Modal.advanced({
      type: Modal.types.iframe,
      title: lang('settings.folders.select', 'Select folders'),
      content: browse.dataset.browserUrl,
      size: Sizes.large,
      buttons: [],
    });
    root[activeDialog] = modal;
    const receive = (event) => {
      const data = event.data;
      const frame = modal.querySelector('iframe');
      if (event.origin !== window.location.origin || !frame || event.source !== frame.contentWindow
        || data?.actionName !== 'typo3:elementBrowser:elementAdded'
        || data.fieldName !== 'autoalt-generation-folders' || typeof data.value !== 'string') return;
      const identifier = data.value;
      if (!/^[1-9][0-9]*:\//.test(identifier)) return;
      if (list.children.length >= 100) {
        status.textContent = lang('settings.folders.invalid', 'Select up to 100 valid, readable folders.');
        return;
      }
      if ([...list.querySelectorAll('input')].some((input) => input.value === identifier)) return;
      const row = document.createElement('li');
      const label = document.createElement('span');
      label.textContent = identifier;
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'settings[generationFolders][]';
      input.value = identifier;
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'btn btn-default btn-sm';
      remove.dataset.folderRemove = '';
      remove.textContent = lang('settings.folders.remove', 'Remove');
      row.append(label, input, remove);
      list.append(row);
      update();
    };
    // Core 13 sends to the outer frame; Core 14 may resolve the editform frame.
    const targets = [...new Set([window, window.top])];
    targets.forEach((target) => target.addEventListener('message', receive));
    modal.addEventListener('typo3-modal-hidden', () => {
      if (root[activeDialog] === modal) delete root[activeDialog];
      targets.forEach((target) => target.removeEventListener('message', receive));
    }, { once: true });
  });
  update();
}

// Backend modules may execute before their form has been inserted. Do not
// depend on the other settings controls or register click listeners twice.
function initializeFolderControls() {
  document.querySelectorAll('[data-autoalt-settings-page]').forEach(initFolderRestrictions);
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initializeFolderControls, { once: true });
} else {
  initializeFolderControls();
}
