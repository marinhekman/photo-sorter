import { Controller } from '@hotwired/stimulus';
import { buildThumb }  from '../thumb_helper.js';

/**
 * Handles per-group interactions:
 *   - inline folder rename (AJAX)
 *   - "show more" thumbnail pagination
 *   - fold / unfold (hides thumbnails, collapsed to a slim bar)
 */
export default class extends Controller {
  static targets = ['labelWrap', 'label', 'editWrap', 'editInput', 'grid', 'body', 'foldBtn'];
  static values  = { key: String };

  connect() {
    // Apply saved fold state on connect (after scanner inserts the element)
    if (this._isFolded()) this._applyFold(false);
  }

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
      this.labelTarget.textContent       = res.label;
      this.editInputTarget.value         = res.label;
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

  // ── Fold / Unfold ──────────────────────────────────────────────────────────

  toggleFold() {
    if (this._isFolded()) {
      this._unfold();
    } else {
      this._fold();
    }
  }

  _fold() {
    this._setFolded(true);
    this._applyFold(true);
    this.dispatch('foldchange', {bubbles: true, detail: {key: this.keyValue, folded: true}});
  }

  _unfold() {
    this._setFolded(false);
    this._applyFold(false);
    this.dispatch('foldchange', {bubbles: true, detail: {key: this.keyValue, folded: false}});
  }

  /** Collapse or expand this group's body in the DOM. */
  _applyFold(animate) {
    const folded = this._isFolded();
    if (this.hasBodyTarget) this.bodyTarget.style.display = folded ? 'none' : '';
    this.element.classList.toggle('group--folded', folded);
    if (this.hasFoldBtnTarget) {
      this.foldBtnTarget.title     = folded ? 'Unfold' : 'Fold';
      this.foldBtnTarget.innerHTML = folded
        ? '<i class="fa-solid fa-chevron-down"></i>'
        : '<i class="fa-solid fa-chevron-up"></i>';
    }
  }

  // ── Persistence ────────────────────────────────────────────────────────────

  /** Storage key shared with scanner for the current dir. */
  _storageKey() {
    const dir = document.querySelector('[data-scanner-dir-value]')?.dataset?.scannerDirValue || '';
    return `photo-sorter:folded:${dir}`;
  }

  _isFolded() {
    try {
      const raw = localStorage.getItem(this._storageKey());
      return raw ? JSON.parse(raw).includes(this.keyValue) : false;
    } catch { return false; }
  }

  _setFolded(folded) {
    try {
      const key = this._storageKey();
      const set = new Set(JSON.parse(localStorage.getItem(key) || '[]'));
      folded ? set.add(this.keyValue) : set.delete(this.keyValue);
      localStorage.setItem(key, JSON.stringify([...set]));
    } catch {}
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  _buildThumb(f) { return buildThumb(f); }

  _toast(msg) {
    this.dispatch('toast', {detail: {msg}, bubbles: true});
  }
}
