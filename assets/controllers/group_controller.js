import { Controller } from '@hotwired/stimulus';

/**
 * Handles per-group interactions:
 *   - inline folder rename (AJAX)
 *   - "show more" thumbnail pagination
 */
export default class extends Controller {
  static targets = ['labelWrap', 'label', 'editWrap', 'editInput', 'grid'];
  static values  = { key: String };

  // ── Rename ─────────────────────────────────────────────────────────────────

  startEdit() {
    this.labelWrapTarget.style.display = 'none';
    this.editWrapTarget.style.display  = 'flex';
    this.editInputTarget.focus();
  }

  cancelEdit() {
    this.labelWrapTarget.style.display = '';
    this.editWrapTarget.style.display  = 'none';
  }

  async saveEdit() {
    const newLabel = this.editInputTarget.value.trim();
    if (!newLabel) return;

    const res = await fetch('/api/rename', {
      method:  'POST',
      headers: {'Content-Type': 'application/json'},
      body:    JSON.stringify({groupKey: this.keyValue, label: newLabel}),
    }).then(r => r.json());

    if (res.ok) {
      this.labelTarget.textContent      = res.label;
      this.editInputTarget.value        = res.label;
      this.labelWrapTarget.style.display = '';
      this.editWrapTarget.style.display  = 'none';
      this._toast('Folder name updated ✓');
    }
  }

  // ── Show more ──────────────────────────────────────────────────────────────

  async loadMore(e) {
    const btn    = e.currentTarget;
    const offset = parseInt(btn.dataset.offset, 10);
    btn.disabled    = true;
    btn.textContent = 'Loading…';

    const data = await fetch(
      `/api/more?groupKey=${encodeURIComponent(this.keyValue)}&offset=${offset}`
    ).then(r => r.json());

    if (!data.ok) return;

    data.items.forEach(f => this.gridTarget.appendChild(this._buildThumb(f)));

    const row = btn.closest('.show-more-row');
    if (data.hasMore) {
      btn.dataset.offset  = data.offset;
      btn.disabled        = false;
      btn.textContent     = 'Show more';
      row.querySelector('.remaining').textContent =
        `(${data.total - data.offset} remaining)`;
    } else {
      row.remove();
    }
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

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

  _toast(msg) {
    // Dispatch up to the scanner controller which owns the toast element
    this.dispatch('toast', {detail: {msg}, bubbles: true});
  }
}
