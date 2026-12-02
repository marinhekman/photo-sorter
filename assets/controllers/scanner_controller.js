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
    this.element.addEventListener('group:foldchange',  e => this._onFoldChange(e.detail));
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

  scan(e) {
    e.preventDefault();
    const dir = this.dirInputTarget.value.trim();
    if (!dir) return;
    history.pushState({}, '', '/?dir=' + encodeURIComponent(dir));
    this._resetUI();
    this._startScan(dir, false);
  }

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

      if (this.groupsContainerTarget.querySelectorAll('.group').length > 0) {
        this.processBarTarget.style.display = 'flex';
      }

      // Rebuild fold rows after each batch so folded groups group up during scan
      requestAnimationFrame(() => this._rebuildFoldRows());

      if (res.done) break;
      await new Promise(r => setTimeout(r, 10));
    }

    // Final rebuild once scan is fully done
    requestAnimationFrame(() => this._rebuildFoldRows());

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

      const row           = el.querySelector('.show-more-row');
      const currentOffset = row ? parseInt(row.querySelector('.show-more-btn').dataset.offset, 10) : 0;
      const initialOffset = group.files.length;

      if (group.hasMore) {
        if (!row) {
          el.querySelector('.group-body').appendChild(this._buildShowMoreRow(group));
        } else if (currentOffset <= initialOffset) {
          row.querySelector('.show-more-btn').dataset.offset = initialOffset;
          row.querySelector('.remaining').textContent = `(${group.hiddenCount} remaining)`;
        }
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
        <button class="btn btn-secondary btn-sm fold-btn"
                data-group-target="foldBtn"
                data-action="click->group#toggleFold"
                title="Fold">
          <i class="fa-solid fa-chevron-up"></i>
        </button>
      </div>
      <div class="group-body" data-group-target="body">
        <div class="thumb-grid" data-group-target="grid"></div>
      </div>`;

    const grid = div.querySelector('.thumb-grid');
    group.files.forEach(f => grid.appendChild(this._buildThumb(f)));
    if (group.hasMore) div.querySelector('.group-body').appendChild(this._buildShowMoreRow(group));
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

  // ── Fold rows ──────────────────────────────────────────────────────────────

  /** Called when a group fires a foldchange event. */
  _onFoldChange({ key, folded }) {
    this._rebuildFoldRows();
  }

  /**
   * Walk all direct children of #groups-container in DOM order.
   * Remove any existing .fold-row elements, then re-insert them around runs of
   * folded .group elements.
   */
  _rebuildFoldRows() {
    const container = this.groupsContainerTarget;

    // Remove existing fold rows and folded bars (clean slate)
    container.querySelectorAll('.fold-row, .folded-bar').forEach(r => r.remove());

    const groups = [...container.querySelectorAll('.group')];
    if (groups.length === 0) return;

    // Always sync visibility: folded groups are hidden, unfolded ones are visible
    groups.forEach(g => {
      g.style.display = g.classList.contains('group--folded') ? 'none' : '';
    });

    // Insert a fold-row before each run of 2+ consecutive folded groups
    let runStart = null;
    const flushRun = (endExclusive) => {
      if (runStart === null) return;
      const run = groups.slice(runStart, endExclusive);
      if (run.length >= 2) {
        const foldRow = this._buildFoldRow(run);
        // Insert before the first hidden group in the run
        container.insertBefore(foldRow, run[0]);
      }
      runStart = null;
    };

    groups.forEach((g, i) => {
      if (g.classList.contains('group--folded')) {
        if (runStart === null) runStart = i;
      } else {
        flushRun(i);
      }
    });
    flushRun(groups.length);
  }

  /**
   * Build a fold-row element for a run of folded groups.
   * Shows a summary and lets the user expand to see individual folded items.
   */
  _buildFoldRow(run) {
    const labels = run.map(g => {
      const lbl = g.querySelector('.folder-label')?.textContent || g.dataset.key;
      return this._esc(lbl);
    });
    const fileCount = run.reduce((s, g) => s + parseInt(g.dataset.total || 0), 0);
    const noun      = run.length === 1 ? 'group' : 'groups';

    const row = document.createElement('div');
    row.className = 'fold-row';
    row.dataset.keys = run.map(g => g.dataset.key).join('\n');

    row.innerHTML = `
      <span class="fold-row-icon"><i class="fa-solid fa-layer-group"></i></span>
      <span class="fold-row-summary">
        ${run.length} folded ${noun} &mdash; ${fileCount} file${fileCount !== 1 ? 's' : ''}
      </span>
      <span class="fold-row-labels">${labels.join(', ')}</span>
      <button class="btn btn-secondary btn-sm fold-row-expand"
              title="Show folded groups individually">
        <i class="fa-solid fa-eye"></i> Show
      </button>`;

    // "Show" toggles between merged fold-row and individual folded bars
    row.querySelector('.fold-row-expand').addEventListener('click', () => {
      this._expandFoldRow(row, run);
    });
    row._foldRun = run; // keep reference for re-collapse

    return row;
  }

  /**
   * Replace a fold-row with a mini-bar for each folded group in the run.
   * Each mini-bar has an "Unfold" button to fully restore that one group.
   */
  _expandFoldRow(foldRow, run) {
    // Build a mini-bar for every group in the run and insert them in place of foldRow
    run.forEach(g => {
      const bar = this._buildFoldedBar(g);
      foldRow.parentNode.insertBefore(bar, foldRow);
    });
    foldRow.remove();
  }

  _buildFoldedBar(groupEl) {
    const label     = groupEl.querySelector('.folder-label')?.textContent || groupEl.dataset.key;
    const fileCount = parseInt(groupEl.dataset.total || 0);
    const key       = groupEl.dataset.key;

    const bar = document.createElement('div');
    bar.className     = 'folded-bar';
    bar.dataset.forKey = key;

    bar.innerHTML = `
      <span class="folded-bar-icon"><i class="fa-solid fa-folder"></i></span>
      <span class="folded-bar-label">${this._esc(label)}</span>
      <span class="folded-bar-count">${fileCount} file${fileCount !== 1 ? 's' : ''}</span>
      <button class="btn btn-secondary btn-sm"
              title="Unfold this group">
        <i class="fa-solid fa-chevron-down"></i> Unfold
      </button>`;

    bar.querySelector('button').addEventListener('click', () => {
      // Find the group controller and call _unfold() on it
      const ctrl = this.application.getControllerForElementAndIdentifier(groupEl, 'group');
      if (ctrl) ctrl.toggleFold();   // was folded → will unfold
      bar.remove();
      // Rebuild fold rows so adjacent groups are re-grouped correctly
      this._rebuildFoldRows();
    });

    return bar;
  }

  _esc(s) {
    return String(s)
      .replace(/&/g,'&amp;').replace(/</g,'&lt;')
      .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
}
