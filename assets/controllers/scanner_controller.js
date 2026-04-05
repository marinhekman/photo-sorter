import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
  static targets = [
    'dirInput', 'progressWrap', 'progressBar', 'progressLabel', 'progressPct',
    'groupsContainer', 'emptyState', 'processBar', 'toast',
    'statGroups', 'statFiles', 'statMoves', 'statDups',
  ];
  static values = { dir: String };

  connect() {
    // Listen for toast events bubbled up from group controllers
    this.element.addEventListener('group:toast', e => this.showToast(e.detail.msg));

    const params = new URLSearchParams(window.location.search);
    const dir    = params.get('dir') || this.dirValue;
    if (dir) {
      this.dirInputTarget.value = dir;
      this._resetUI();
      this._startScan(dir);
    }
  }

  // Called by the Scan form submit — uses cache if available
  scan(e) {
    e.preventDefault();
    const dir = this.dirInputTarget.value.trim();
    if (!dir) return;
    history.pushState({}, '', '/?dir=' + encodeURIComponent(dir));
    this._resetUI();
    this._startScan(dir, false);
  }

  // Called by the ↺ Rescan button — forces a fresh network traversal
  rescan(e) {
    e.preventDefault();
    const dir = this.dirInputTarget.value.trim();
    if (!dir) return;
    this._resetUI();
    this._startScan(dir, true);
  }

  // ── Private ────────────────────────────────────────────────────────────────

  _resetUI() {
    this.groupsContainerTarget.innerHTML = '';
    this.processBarTarget.style.display  = 'none';
    this.emptyStateTarget.style.display  = 'none';
    this.progressWrapTarget.style.display = '';
    ['statGroups','statFiles','statMoves','statDups'].forEach(t => {
      this[t + 'Target'].textContent = '0';
    });
  }

  async _startScan(dir, force = false) {
    this._setProgress(0, 'Collecting files…');

    let initRes;
    try {
      const resp = await fetch('/api/scan/init', {
        method:  'POST',
        headers: {'Content-Type': 'application/json'},
        body:    JSON.stringify({dir, force}),
      });
      const text = await resp.text();
      console.log('scan/init raw response:', text);
      initRes = JSON.parse(text);
    } catch (err) {
      this._setProgress(0, '❌ Network error: ' + err.message);
      return;
    }

    if (!initRes.ok) {
      this._setProgress(0, '❌ ' + (initRes.error || 'Scan failed'));
      return;
    }

    const total = initRes.total;
    if (total === 0) {
      this._setProgress(100, 'No supported images found.');
      return;
    }

    let processed = 0;
    this._setProgress(0, `Processing 0 / ${total} images…`);

    while (true) {
      let res;
      try {
        res = await fetch('/api/scan/batch', {method: 'POST'}).then(r => r.json());
      } catch (err) {
        this._setProgress(0, '❌ Batch error: ' + err.message);
        break;
      }
      if (!res.ok) break;

      processed += res.processed;
      this._setProgress(
        Math.round((processed / total) * 100),
        `Processing ${processed} / ${total} images…`
      );

      for (const group of Object.values(res.groups)) {
        this._upsertGroup(group);
      }

      if (res.done) break;
      await new Promise(r => setTimeout(r, 10));
    }

    this._setProgress(100, `Done — ${processed} images processed.`);
    setTimeout(() => this.progressWrapTarget.style.display = 'none', 2000);

    if (this.groupsContainerTarget.querySelectorAll('.group').length > 0) {
      this.processBarTarget.style.display = 'flex';
    }
  }

  _setProgress(pct, label) {
    this.progressWrapTarget.style.display    = '';
    this.progressBarTarget.style.width       = pct + '%';
    this.progressLabelTarget.textContent     = label;
    this.progressPctTarget.textContent       = (pct > 0 && pct < 100) ? pct + '%' : '';
  }

  _upsertGroup(group) {
    const container = this.groupsContainerTarget;
    let el = container.querySelector(`.group[data-key="${CSS.escape(group.key)}"]`);

    if (!el) {
      el = this._buildGroupEl(group);
      const groups = [...container.querySelectorAll('.group')];
      const after  = groups.find(g => g.dataset.key > group.key);
      after ? container.insertBefore(el, after) : container.appendChild(el);
    } else {
      el.dataset.total = group.totalFiles;
      el.dataset.dups  = group.files.filter(f => f.isDuplicate).length;
      el.querySelector('.folder-label').textContent = group.label;
      el.querySelector('.badge-count').textContent  =
        `${group.totalFiles} file${group.totalFiles !== 1 ? 's' : ''}`;

      const grid = el.querySelector('.thumb-grid');
      group.files.forEach(f => {
        if (!grid.querySelector(`[data-path="${CSS.escape(f.path)}"]`)) {
          grid.appendChild(this._buildThumb(f));
        }
      });

      const row = el.querySelector('.show-more-row');
      if (group.hasMore) {
        if (row) {
          row.querySelector('.show-more-btn').dataset.offset = group.files.length;
          row.querySelector('.remaining').textContent = `(${group.hiddenCount} remaining)`;
        } else {
          el.appendChild(this._buildShowMoreRow(group));
        }
      } else if (row) {
        row.remove();
      }
    }
    this._updateStats();
  }

  _buildGroupEl(group) {
    const div = document.createElement('div');
    div.className     = 'group';
    div.dataset.key   = group.key;
    div.dataset.total = group.totalFiles;
    div.dataset.dups  = group.files.filter(f => f.isDuplicate).length;
    // data-controller wires the group Stimulus controller
    div.setAttribute('data-controller', 'group');
    div.setAttribute('data-group-key-value', group.key);

    div.innerHTML = `
      <div class="group-header">
        <div class="folder-label-wrap" data-group-target="labelWrap">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="#a8dadc"><path d="M10 4H2v16h20V6H12l-2-2z"/></svg>
          <span class="folder-label" data-group-target="label">${this._esc(group.label)}</span>
          <span class="edit-trigger btn-sm" data-action="click->group#startEdit">✏ rename</span>
        </div>
        <div class="folder-edit" data-group-target="editWrap" style="display:none;">
          <input class="edit-input" type="text" value="${this._esc(group.label)}"
                 maxlength="120" data-group-target="editInput">
          <button class="btn btn-primary btn-sm" data-action="click->group#saveEdit">Save</button>
          <button class="btn btn-secondary btn-sm" data-action="click->group#cancelEdit">Cancel</button>
        </div>
        <span class="badge-count">${group.totalFiles} file${group.totalFiles !== 1 ? 's' : ''}</span>
      </div>
      <div class="thumb-grid" data-group-target="grid"></div>`;

    const grid = div.querySelector('.thumb-grid');
    group.files.forEach(f => grid.appendChild(this._buildThumb(f)));
    if (group.hasMore) div.appendChild(this._buildShowMoreRow(group));
    return div;
  }

  _buildShowMoreRow(group) {
    const row = document.createElement('div');
    row.className = 'show-more-row';
    row.innerHTML = `
      <button class="btn btn-secondary btn-sm show-more-btn"
              data-offset="${group.files.length}"
              data-action="click->group#loadMore">Show more</button>
      <span class="remaining">(${group.hiddenCount} remaining)</span>`;
    return row;
  }

  _buildThumb(f) {
    const div       = document.createElement('div');
    div.className   = 'thumb-item' +
      (f.isDuplicate ? ' duplicate' : '') +
      (f.isRenamed   ? ' renamed'   : '');
    div.dataset.path = f.path;

    const img   = document.createElement('img');
    img.src     = f.thumbUrl;
    img.alt     = f.basename;
    img.loading = 'lazy';
    img.width   = 120;
    img.height  = 120;

    const fname       = document.createElement('div');
    fname.className   = 'fname';
    fname.textContent = f.isDuplicate
      ? `🗑 ${f.basename}`
      : (f.isRenamed ? `${f.basename} → ${f.targetFile}` : f.basename);

    if (f.isDuplicate) {
      const b = document.createElement('span');
      b.className = 'badge badge-dup'; b.textContent = 'DUP';
      div.appendChild(b);
    } else if (f.isRenamed) {
      const b = document.createElement('span');
      b.className = 'badge badge-renamed'; b.textContent = 'RENAME';
      div.appendChild(b);
    }
    div.appendChild(img);
    div.appendChild(fname);
    return div;
  }

  _updateStats() {
    let groups = 0, files = 0, moves = 0, dups = 0;
    this.groupsContainerTarget.querySelectorAll('.group').forEach(g => {
      groups++;
      const total = parseInt(g.dataset.total || 0);
      const d     = parseInt(g.dataset.dups  || 0);
      files += total; dups += d; moves += (total - d);
    });
    this.statGroupsTarget.textContent = groups;
    this.statFilesTarget.textContent  = files;
    this.statMovesTarget.textContent  = moves;
    this.statDupsTarget.textContent   = dups;
  }

  showToast(msg) {
    const t = this.toastTarget;
    t.textContent     = msg;
    t.style.display   = 'block';
    t.style.animation = 'none';
    void t.offsetWidth;
    t.style.animation = 'fadeout 2.5s forwards';
    setTimeout(() => t.style.display = 'none', 2600);
  }

  _esc(s) {
    return String(s)
      .replace(/&/g,'&amp;').replace(/</g,'&lt;')
      .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
}
