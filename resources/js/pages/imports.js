/*
 * Import wizard (data-page="imports"): choose type + file → match columns →
 * preview → run in batches → result. The page drives batches while it is
 * open; if it is closed the scheduler finishes the import in the background.
 */
(function () {
  'use strict';

  const AlbaBook = window.AlbaBook;
  const api = AlbaBook.api;
  const ui = AlbaBook.ui;
  const el = ui.el;

  const TYPE_LABELS = {
    customers: 'Customers', services: 'Services & prices', staff: 'Staff', appointments: 'Future appointments',
  };
  const DESTINATIONS = {
    customers: ['/customers', 'View customers'], services: ['/services', 'View services'],
    staff: ['/staff', 'View staff'], appointments: ['/appointments', 'View appointments'],
  };
  const STATUS_TONES = {
    mapping: 'neutral', ready: 'neutral', queued: 'info', running: 'info', completed: 'success', failed: 'danger', cancelled: 'neutral',
  };
  const STATUS_LABELS = {
    mapping: 'Not started', ready: 'Checked', queued: 'Waiting', running: 'Importing', completed: 'Done', failed: 'Stopped', cancelled: 'Cancelled',
  };

  const plural = (n, word) => n.toLocaleString() + ' ' + word + (n === 1 ? '' : 's');

  /* ui.setBusy restores plain text, so buttons with an icon are rebuilt. */
  function label(button, icon, text) {
    const i = el('i', 'fa-solid ' + icon);
    i.setAttribute('aria-hidden', 'true');
    button.replaceChildren(i, document.createTextNode(' ' + text));
  }

  AlbaBook.pages.register('imports', function (root) {
    const steps = {};
    root.querySelectorAll('[data-import-step]').forEach((node) => { steps[node.dataset.importStep] = node; });
    const typeInputs = Array.from(root.querySelectorAll('[data-import-type]'));
    const fileInput = root.querySelector('[data-import-file]');
    const drop = root.querySelector('[data-import-drop]');
    const uploadError = root.querySelector('[data-import-upload-error]');
    const mappingBody = root.querySelector('[data-import-mapping]');
    const optionsHost = root.querySelector('[data-import-options]');
    const mapError = root.querySelector('[data-import-map-error]');
    const runHost = root.querySelector('[data-import-run]');
    const historyBody = root.querySelector('[data-import-history]');
    const canOverride = root.dataset.canOverride === '1';
    const startBtn = root.querySelector('[data-import-start]');

    const state = { type: root.dataset.selected, job: null, mapping: [], fields: [], polling: false, stopped: false };

    function show(...names) {
      Object.entries(steps).forEach(([name, node]) => {
        if (name !== 'choose') node.hidden = !names.includes(name);
      });
      const last = steps[names[names.length - 1]];
      if (last && last !== steps.choose) last.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    /* -------------------------------------------------- step 1: choose */
    function updateTemplates() {
      root.querySelectorAll('[data-import-template]').forEach((link) => {
        link.href = '/api/imports/templates/' + state.type + '/' + link.dataset.importTemplate;
      });
    }
    typeInputs.forEach((input) => input.addEventListener('change', () => {
      state.type = input.value;
      updateTemplates();
      if (state.job && ['mapping', 'ready'].includes(state.job.status)) reset();
    }));
    updateTemplates();

    function reset() {
      state.job = null;
      state.stopped = true;
      runHost.replaceChildren();
      if (fileInput) fileInput.value = '';
      uploadError.textContent = '';
      show();
      root.querySelector('[data-import-step="choose"]').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    root.querySelector('[data-import-restart]').addEventListener('click', () => {
      if (state.job && ['mapping', 'ready'].includes(state.job.status)) {
        api.post('/api/imports/' + state.job.uuid + '/cancel', {}).catch(() => {}).finally(loadHistory);
      }
      reset();
    });

    function uploadFile(file) {
      uploadError.textContent = '';
      if (!file) return;
      if (!/\.(xlsx|csv)$/i.test(file.name)) {
        uploadError.textContent = /\.xls$/i.test(file.name)
          ? 'Old Excel (.xls) files are not supported. In Excel choose File → Save As → Excel Workbook (.xlsx).'
          : 'Upload an Excel (.xlsx) or CSV file.';
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        uploadError.textContent = 'The file is larger than 5 MB. Split it into smaller files.';
        return;
      }
      drop.classList.add('is-dragover');
      const label = drop.querySelector('span');
      const original = label.textContent;
      label.textContent = 'Reading ' + file.name + '…';
      api.upload('/api/imports', file, { query: { type: state.type, filename: file.name } })
        .then((data) => {
          state.job = data.import;
          renderMapping(data.mapping);
          loadHistory();
        })
        .catch((error) => { uploadError.textContent = error.message || 'Could not read the file.'; })
        .finally(() => {
          drop.classList.remove('is-dragover');
          label.textContent = original;
          if (fileInput) fileInput.value = '';
        });
    }
    fileInput.addEventListener('change', () => uploadFile(fileInput.files[0]));
    ['dragenter', 'dragover'].forEach((name) => drop.addEventListener(name, (event) => {
      event.preventDefault();
      drop.classList.add('is-dragover');
    }));
    ['dragleave', 'drop'].forEach((name) => drop.addEventListener(name, (event) => {
      event.preventDefault();
      drop.classList.remove('is-dragover');
    }));
    drop.addEventListener('drop', (event) => {
      const file = event.dataTransfer && event.dataTransfer.files[0];
      if (file) uploadFile(file);
    });

    /* ----------------------------------------------- step 2: match columns */
    function renderMapping(screen) {
      state.fields = screen.fields;
      state.mapping = screen.mapping.slice();
      root.querySelector('[data-import-file-summary]').textContent =
        state.job.filename + ' · ' + plural(state.job.total, 'row') + ' · ' + TYPE_LABELS[state.job.type];

      mappingBody.replaceChildren(...screen.headers.map((header, column) => {
        const tr = el('tr');
        tr.append(el('td', 'font-medium text-ink', header));
        const samples = screen.sample.map((row) => row[column]).filter((v) => v !== '' && v !== undefined).slice(0, 3);
        tr.append(el('td', 'max-w-xs truncate text-sm text-muted', samples.length ? samples.join(' · ') : '—'));
        const td = el('td');
        const select = el('select', 'input select');
        select.setAttribute('aria-label', 'Import "' + header + '" into');
        const skip = el('option', '', "Don't import");
        skip.value = '';
        select.append(skip);
        screen.fields.forEach((field) => {
          const option = el('option', '', field.label + (field.required ? ' *' : ''));
          option.value = field.key;
          if (field.hint) option.title = field.hint;
          select.append(option);
        });
        select.value = state.mapping[column] || '';
        select.addEventListener('change', () => {
          // One column per field: picking a field elsewhere frees it here.
          if (select.value !== '') {
            state.mapping = state.mapping.map((v, i) => (i !== column && v === select.value ? '' : v));
          }
          state.mapping[column] = select.value;
          syncSelects();
        });
        td.append(select);
        tr.append(td);
        return tr;
      }));
      renderOptions();
      mapError.textContent = '';
      show('map');
    }

    function syncSelects() {
      mappingBody.querySelectorAll('select').forEach((select, column) => { select.value = state.mapping[column] || ''; });
    }

    function renderOptions() {
      const nodes = [];
      if (state.job.type === 'appointments') {
        nodes.push(info('Existing bookings are never changed. Rows already imported are skipped, so you can safely upload the same file again. Customers are not sent a new confirmation; reminders are sent as usual.'));
        if (canOverride) {
          const label = el('label', 'rule-option');
          const box = el('input');
          box.type = 'checkbox';
          box.dataset.importOption = 'allow_outside_hours';
          box.className = 'mt-1';
          const text = el('span');
          text.append(el('span', 'block font-semibold text-ink', 'Allow outside working hours'));
          text.append(el('span', 'mt-1 block text-sm text-muted', 'Import bookings even if they fall outside staff hours. Clashes with other bookings are never allowed.'));
          label.append(box, text);
          nodes.push(label);
        }
      } else {
        const noun = { customers: 'customer', services: 'service', staff: 'staff member' }[state.job.type];
        const match = { customers: 'same phone or email', services: 'same name', staff: 'same phone, email or name' }[state.job.type];
        [['skip', 'Skip rows that already exist', 'If a ' + noun + ' with the ' + match + ' is already in AlbaBook, leave it as it is.'],
          ['update', 'Update rows that already exist', 'Fill in the details from your file. Empty cells never erase what is saved.']].forEach(([value, title, body], i) => {
          const label = el('label', 'rule-option');
          const radio = el('input');
          radio.type = 'radio';
          radio.name = 'import_duplicates';
          radio.value = value;
          radio.className = 'mt-1';
          radio.checked = i === 0;
          const text = el('span');
          text.append(el('span', 'block font-semibold text-ink', title));
          text.append(el('span', 'mt-1 block text-sm text-muted', body));
          label.append(radio, text);
          nodes.push(label);
        });
      }
      optionsHost.replaceChildren(...nodes);
    }

    function info(text) {
      const box = el('div', 'alert alert-info md:col-span-2');
      const icon = el('i', 'fa-solid fa-circle-info');
      icon.setAttribute('aria-hidden', 'true');
      box.append(icon, el('p', 'alert-text', text));
      return box;
    }

    function options() {
      const checked = optionsHost.querySelector('input[name="import_duplicates"]:checked');
      const outside = optionsHost.querySelector('[data-import-option="allow_outside_hours"]');
      return { duplicates: checked ? checked.value : 'skip', allow_outside_hours: !!(outside && outside.checked) };
    }

    const checkBtn = root.querySelector('[data-import-check]');
    checkBtn.addEventListener('click', () => {
      mapError.textContent = '';
      ui.setBusy(checkBtn, true, 'Checking…');
      api.post('/api/imports/' + state.job.uuid + '/preview', { mapping: state.mapping, options: options() })
        .then((data) => {
          state.job.status = 'ready';
          renderPreview(data.preview);
        })
        .catch((error) => { mapError.textContent = error.message || 'Could not check the file.'; })
        .finally(() => {
          ui.setBusy(checkBtn, false);
          label(checkBtn, 'fa-magnifying-glass', 'Check my file');
        });
    });

    /* -------------------------------------------------- step 3: preview */
    function count(value, label, tone, icon) {
      const box = el('div', 'import-count');
      const head = el('div', 'flex items-center gap-2 text-sm text-muted');
      const i = el('i', 'fa-solid ' + icon + ' text-' + tone);
      i.setAttribute('aria-hidden', 'true');
      head.append(i, el('span', '', label));
      box.append(head, el('p', 'mt-1 text-2xl font-semibold text-ink', value.toLocaleString()));
      return box;
    }

    function renderPreview(preview) {
      const c = preview.counts;
      const tiles = [count(c.new, 'Will be added', 'success', 'fa-circle-plus')];
      if (preview.options.duplicates === 'update') tiles.push(count(c.update, 'Will be updated', 'info', 'fa-pen'));
      else tiles.push(count(c.duplicate, state.job.type === 'appointments' ? 'Already imported (skipped)' : 'Already exist (skipped)', 'muted', 'fa-clone'));
      tiles.push(count(c.invalid, 'Have problems (skipped)', c.invalid ? 'danger' : 'muted', 'fa-triangle-exclamation'));
      root.querySelector('[data-import-counts]').replaceChildren(...tiles);

      const problems = root.querySelector('[data-import-problems]');
      if (preview.errors.length) {
        const list = el('ul', 'mt-2 max-h-64 space-y-1 overflow-y-auto rounded-lg border border-line p-3 text-sm');
        preview.errors.forEach((e) => {
          const li = el('li');
          li.append(el('span', 'font-medium text-ink', 'Row ' + e.row + ': '), el('span', 'text-muted', e.reason));
          list.append(li);
        });
        if (preview.more_errors) list.append(el('li', 'text-muted', '…and ' + plural(preview.more_errors, 'more row') + '.'));
        problems.replaceChildren(
          el('h4', 'text-sm font-semibold text-ink', 'Rows that will be skipped'),
          list,
          el('p', 'mt-2 text-xs text-muted', 'After the import you can download these rows, fix them and upload that file again.'),
        );
      } else {
        problems.replaceChildren();
      }

      const examples = root.querySelector('[data-import-examples]');
      if (preview.examples.length) {
        const wrap = el('div', 'overflow-x-auto');
        const table = el('table', 'data-table');
        const keys = Object.keys(preview.examples[0].values).filter((k) => !/^(category|branch_ids)$/.test(k) || preview.examples.some((x) => x.values[k]));
        const thead = el('thead');
        const htr = el('tr');
        htr.append(el('th', '', 'Row'));
        keys.forEach((k) => htr.append(el('th', '', k.replace(/_/g, ' ').replace(/ e164$/, ''))));
        thead.append(htr);
        const tbody = el('tbody');
        preview.examples.forEach((x) => {
          const tr = el('tr');
          tr.append(el('td', 'text-muted', String(x.row)));
          keys.forEach((k) => tr.append(el('td', '', x.values[k] || '—')));
          tbody.append(tr);
        });
        table.append(thead, tbody);
        wrap.append(table);
        examples.replaceChildren(el('h4', 'mb-2 text-sm font-semibold text-ink', 'How your first rows will be saved'), wrap);
      } else {
        examples.replaceChildren();
      }

      const toImport = c.new + (preview.options.duplicates === 'update' ? c.update : 0);
      state.toImport = toImport;
      label(startBtn, 'fa-play', toImport === 0 ? 'Nothing to import' : 'Import ' + plural(toImport, 'row'));
      startBtn.disabled = toImport === 0;
      show('map', 'preview');
    }

    root.querySelector('[data-import-back]').addEventListener('click', () => show('map'));

    startBtn.addEventListener('click', () => {
      ui.setBusy(startBtn, true, 'Starting…');
      api.post('/api/imports/' + state.job.uuid + '/start', {})
        .then((data) => {
          state.job = data.import;
          follow();
        })
        .catch((error) => AlbaBook.toast(error.message || 'Could not start the import.', 'danger'))
        .finally(() => {
          ui.setBusy(startBtn, false);
          label(startBtn, 'fa-play', 'Import ' + plural(state.toImport || 0, 'row'));
        });
    });

    /* ------------------------------------------- step 4: progress + result */
    function follow() {
      show('run');
      renderRun(state.job);
      state.stopped = false;
      if (state.polling) return;
      state.polling = true;
      const tick = () => {
        if (state.stopped || !root.isConnected) { state.polling = false; return; }
        if (!['queued', 'running'].includes(state.job.status)) {
          state.polling = false;
          loadHistory();
          return;
        }
        api.post('/api/imports/' + state.job.uuid + '/continue', {})
          .then((data) => {
            state.job = data.import;
            renderRun(state.job);
          })
          .catch(() => { /* network blip: try again; the scheduler keeps going anyway */ })
          .finally(() => setTimeout(tick, state.job.status === 'running' ? 150 : 1500));
      };
      tick();
    }

    function renderRun(job) {
      const nodes = [];
      const active = ['queued', 'running'].includes(job.status);
      if (active) {
        nodes.push(el('h3', 'text-lg font-semibold text-ink', 'Importing ' + TYPE_LABELS[job.type].toLowerCase() + '…'));
        const bar = el('div', 'import-progress mt-4');
        bar.setAttribute('role', 'progressbar');
        bar.setAttribute('aria-valuemin', '0');
        bar.setAttribute('aria-valuemax', '100');
        bar.setAttribute('aria-valuenow', String(job.progress));
        const fill = el('span');
        fill.style.width = Math.max(2, job.progress) + '%';
        bar.append(fill);
        nodes.push(bar);
        nodes.push(el('p', 'mt-2 text-sm text-muted', job.processed.toLocaleString() + ' of ' + plural(job.total, 'row') + ' · ' + job.progress + '%'));
        nodes.push(el('p', 'mt-3 text-xs text-muted', 'You can leave this page — the import carries on in the background.'));
      } else {
        const ok = job.status === 'completed';
        const head = el('div', 'flex items-center gap-3');
        const icon = el('span', 'stat-icon ' + (ok ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger'));
        const i = el('i', 'fa-solid ' + (ok ? 'fa-circle-check' : (job.status === 'cancelled' ? 'fa-ban' : 'fa-triangle-exclamation')));
        i.setAttribute('aria-hidden', 'true');
        icon.append(i);
        head.append(icon, el('h3', 'text-lg font-semibold text-ink', ok ? 'Import finished' : (job.status === 'cancelled' ? 'Import cancelled' : 'Import stopped')));
        nodes.push(head);
        if (job.error) nodes.push(el('p', 'mt-2 text-sm text-danger', job.error));
      }
      nodes.push(el('p', 'mt-4 text-base text-ink', summary(job)));

      const actions = el('div', 'mt-5 flex flex-wrap gap-2');
      if (job.has_skipped_file) {
        actions.append(link('/api/imports/' + job.uuid + '/skipped/xlsx', 'Skipped rows (Excel)', 'fa-file-excel', true));
        actions.append(link('/api/imports/' + job.uuid + '/skipped/csv', 'Skipped rows (CSV)', 'fa-file-csv', true));
      }
      if (!active) {
        const [href, text] = DESTINATIONS[job.type];
        actions.append(link(href, text, 'fa-arrow-right', false));
        const again = el('button', 'btn btn-ghost btn-md', 'Import another file');
        again.type = 'button';
        again.addEventListener('click', reset);
        actions.append(again);
      } else {
        const cancel = el('button', 'btn btn-ghost btn-md', 'Stop import');
        cancel.type = 'button';
        cancel.addEventListener('click', () => {
          ui.confirm({ title: 'Stop this import?', message: 'Rows already imported stay. The rest are not imported.', confirmLabel: 'Stop import', danger: true })
            .then((yes) => {
              if (!yes) return;
              api.post('/api/imports/' + job.uuid + '/cancel', {}).then((data) => {
                state.job = data.import;
                renderRun(state.job);
                loadHistory();
              });
            });
        });
        actions.append(cancel);
      }
      nodes.push(actions);
      runHost.replaceChildren(...nodes);
    }

    function summary(job) {
      const parts = [];
      parts.push(job.created.toLocaleString() + ' imported');
      if (job.updated) parts.push(job.updated.toLocaleString() + ' updated');
      parts.push(job.skipped.toLocaleString() + ' skipped');
      return parts.join(', ') + '.';
    }

    function link(href, text, icon, download) {
      const a = el('a', download ? 'btn btn-secondary btn-md' : 'btn btn-primary btn-md');
      a.href = href;
      if (download) a.setAttribute('download', '');
      const i = el('i', 'fa-solid ' + icon);
      i.setAttribute('aria-hidden', 'true');
      a.append(i, el('span', '', text));
      return a;
    }

    /* -------------------------------------------------------- history */
    function loadHistory() {
      api.get('/api/imports').then((data) => {
        const rows = data.imports || [];
        if (!rows.length) {
          const tr = el('tr');
          const td = el('td', 'py-6 text-center text-sm text-muted', 'No imports yet.');
          td.colSpan = 5;
          tr.append(td);
          historyBody.replaceChildren(tr);
          return;
        }
        historyBody.replaceChildren(...rows.map((job) => {
          const tr = el('tr');
          let when = job.created_at;
          try { when = new Date(job.created_at.replace(' ', 'T') + 'Z').toLocaleString(); } catch (e) { /* keep */ }
          tr.append(el('td', 'whitespace-nowrap text-sm', when));
          tr.append(el('td', '', TYPE_LABELS[job.type]));
          tr.append(el('td', 'max-w-xs truncate text-sm', job.filename));
          const result = el('td');
          result.append(el('span', 'badge badge-' + (STATUS_TONES[job.status] || 'neutral'), STATUS_LABELS[job.status] || job.status));
          if (['running', 'queued', 'completed', 'failed', 'cancelled'].includes(job.status) && job.processed) {
            result.append(el('span', 'ml-2 text-sm text-muted', summary(job)));
          }
          tr.append(result);
          const actions = el('td', 'text-right');
          if (job.has_skipped_file) {
            const a = el('a', 'text-sm font-medium text-primary-strong hover:underline', 'Skipped rows');
            a.href = '/api/imports/' + job.uuid + '/skipped/xlsx';
            a.setAttribute('download', '');
            actions.append(a);
          } else if (['queued', 'running'].includes(job.status)) {
            const b = el('button', 'text-sm font-medium text-primary-strong hover:underline', 'Show progress');
            b.type = 'button';
            b.addEventListener('click', () => { state.job = job; follow(); });
            actions.append(b);
          }
          tr.append(actions);
          return tr;
        }));
        // Pick up an import still running from an earlier visit.
        const live = rows.find((job) => ['queued', 'running'].includes(job.status));
        if (live && !state.job) {
          state.job = live;
          follow();
        }
      }).catch(() => {});
    }

    loadHistory();
    show();
    return () => { state.stopped = true; };
  });
})();
