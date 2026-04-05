import { Controller } from '@hotwired/stimulus';
import { buildThumb }  from '../thumb_helper.js';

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

  _buildThumb(f) { return buildThumb(f); }

  _toast(msg) {
    // Dispatch up to the scanner controller which owns the toast element
    this.dispatch('toast', {detail: {msg}, bubbles: true});
  }
}
