import { Controller } from '@hotwired/stimulus';
import { buildThumb }  from '../thumb_helper.js';

export default class extends Controller {
  static targets = [
    'dirInput', 'progressWrap', 'progressBar', 'progressLabel', 'progressPct',
    'groupsContainer', 'emptyState', 'processBar', 'processBtn', 'selectedCount',
    'toast', 'videoModal', 'videoPlayer', 'videoFname',
    'statGroups', 'statFiles', 'statMoves', 'statDups',
  ];
  static values = { dir: String };

  connect() {
    this.element.addEventListener('group:toast',       e => this.showToast(e.detail.msg));
    this.element.addEventListener('group:playvideo',   e => this.openVideo(e.detail.path, e.detail.basename));
    // Close modal on Escape
    this._keyHandler = e => { if (e.key === 'Escape') this.closeVideo(); };
    document.addEventListener('keydown', this._keyHandler);

    const dir = this.dirValue || new URLSearchParams(window.location.search).get('dir');
    if (dir) {
      this.dirInputTarget.value = dir;
      this._resetUI();
      this._startScan(dir, false);
    }
  }

  disconnect() {
    document.removeEventListener('keydown', this._keyHandler);
  }

  openVideo(path, basename) {
    const player = this.videoPlayerTarget;
    player.src   = '/api/video?path=' + encodeURIComponent(path);
    this.videoFnameTarget.textContent    = basename;
    this.videoModalTarget.style.display  = 'flex';
    player.load();
    player.play().catch(() => {});
  }

  closeVideo() {
    const player = this.videoPlayerTarget;
    player.pause();
    player.src                           = '';
    this.videoModalTarget.style.display  = 'none';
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

    // Cached scan — all groups returned immediately
    if (initRes.cached) {
      for (const group of Object.values(initRes.groups)) {
        this._upsertGroup(group);
      }
      this._setProgress(100, `Loaded from cache — ${initRes.total} files.`);
      setTimeout(() => this.progressWrapTarget.style.display = 'none', 1500);
      if (this.groupsContainerTarget.querySelectorAll('.group').length > 0) {
        this.processBarTarget.style.display = 'flex';
      }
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

      // Show process bar as soon as we have at least one group — don't wait for done
      if (this.groupsContainerTarget.querySelectorAll('.group').length > 0) {
        this.processBarTarget.style.display = 'flex';
      }

      if (res.done) break;
      await new Promise(r => setTimeout(r, 10));
    }

    this._setProgress(100, `Done — ${processed} images processed.`);
    setTimeout(() => this.progressWrapTarget.style.display = 'none', 2000);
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
      // Sort descending — newest date (highest key) first
      const before = groups.find(g => g.dataset.key < group.key);
      before ? container.insertBefore(el, before) : container.appendChild(el);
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

      // Only update show-more if the user hasn't paginated beyond the initial batch.
      // If they have, the row already has the correct offset — don't reset it.
      const row            = el.querySelector('.show-more-row');
      const currentOffset  = row ? parseInt(row.querySelector('.show-more-btn').dataset.offset, 10) : 0;
      const initialOffset  = group.files.length;

      if (group.hasMore) {
        if (!row) {
          // No row yet — add one
          el.appendChild(this._buildShowMoreRow(group));
        } else if (currentOffset <= initialOffset) {
          // User hasn't gone beyond initial batch — safe to update
          row.querySelector('.show-more-btn').dataset.offset = initialOffset;
          row.querySelector('.remaining').textContent = `(${group.hiddenCount} remaining)`;
        }
        // If currentOffset > initialOffset, user has paginated — leave row alone
      } else if (row && currentOffset <= initialOffset) {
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
        <input type="checkbox" class="group-checkbox" data-key="${this._esc(group.key)}"
               data-action="change->scanner#toggleGroup">
        <div class="folder-label-wrap" data-group-target="labelWrap">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="#a8dadc"><path d="M10 4H2v16h20V6H12l-2-2z"/></svg>
          <span class="folder-label" data-group-target="label">${this._esc(group.label)}</span>
          ${group.hasExifLabel ? '<i class="fa-solid fa-tag exif-label-icon" title="Folder name from EXIF Artist field"></i>' : ''}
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

  _buildThumb(f) { return buildThumb(f); }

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

  toggleSelectAll(e) {
    const checked = e.target.checked;
    this.groupsContainerTarget.querySelectorAll('.group-checkbox').forEach(cb => {
      cb.checked = checked;
      cb.closest('.group').classList.toggle('selected', checked);
    });
    this._updateSelection();
  }

  async processSelected() {
    const keys = [...this.groupsContainerTarget.querySelectorAll('.group-checkbox:checked')]
      .map(cb => cb.dataset.key);

    if (keys.length === 0) return;

    const sourceDir = this.dirInputTarget.value.trim();
    const noun = keys.length === 1 ? 'folder' : 'folders';
    if (!confirm(`Process ${keys.length} selected ${noun}? This cannot be undone.`)) return;

    try {
      const res = await fetch('/process', {
        method:  'POST',
        headers: {'Content-Type': 'application/json'},
        body:    JSON.stringify({keys, dir: sourceDir}),
      }).then(r => r.text());

      // Server returns rendered HTML for the done page — navigate to it
      document.open();
      document.write(res);
      document.close();
    } catch (err) {
      this.showToast('❌ Error: ' + err.message);
    }
  }

  _updateSelection() {
    const checked = this.groupsContainerTarget.querySelectorAll('.group-checkbox:checked').length;
    this.selectedCountTarget.textContent = checked;
    this.processBtnTarget.disabled = checked === 0;
  }

  toggleGroup(e) {
    const cb    = e.target;
    const group = cb.closest('.group');
    group.classList.toggle('selected', cb.checked);
    this._updateSelection();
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