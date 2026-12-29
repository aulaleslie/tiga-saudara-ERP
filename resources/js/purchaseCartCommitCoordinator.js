/**
 * Purchase Cart Commit & Revision Coordinator.
 *
 * Revision / Commit Contract:
 * 1. User edits to `unit_price` or `line_total` are recorded in chronological order
 *    keyed by immutable `lineId` + `field`. A newer edit on the same line/field
 *    supersedes the earlier pending value while advancing the edit sequence token.
 * 2. Enter, Tab, blur, and Save all flow through `flushPendingEdits(commitFn)`.
 *    Commits are serialized so requests execute in order and delayed/superseded
 *    responses (whose token is older than the latest edit) cannot clear newer
 *    pending inputs or re-enable an invalid save.
 * 3. `coordinateSave(options)` awaits `flushPendingEdits` first. Only when the
 *    child cart reports `{ ok: true, revision }` with no newer pending edits does
 *    it invoke `submitFn(revision)`. The server verifies `expectedCartRevision`
 *    before reading/normalizing the cart, blocking stale saves.
 * 4. Duplicate save clicks while a commit or save is already in flight are ignored.
 */

export function createPurchaseCartCommitCoordinator() {
  let pendingQueue = [];
  let editSeq = 0;
  let inFlightFlush = null;
  let isSaving = false;
  let lastCommittedRevision = null;
  let lastValidationOk = true;

  function findIndex(lineId, field) {
    return pendingQueue.findIndex(
      (item) => item.lineId === lineId && item.field === field
    );
  }

  function recordPendingEdit({ lineId, rowId, productId, field, value }) {
    editSeq += 1;
    const entry = {
      lineId: String(lineId || rowId || ''),
      rowId: String(rowId || ''),
      productId: Number(productId || 0),
      field: String(field),
      value,
      seq: editSeq,
    };

    const existingIdx = findIndex(entry.lineId, entry.field);
    if (existingIdx !== -1) {
      pendingQueue.splice(existingIdx, 1);
    }
    pendingQueue.push(entry);
    return entry.seq;
  }

  function getPendingEdits() {
    return pendingQueue.map((item) => ({ ...item }));
  }

  function hasPendingEdits() {
    return pendingQueue.length > 0;
  }

  function hasPendingEdit(lineId, field) {
    return findIndex(String(lineId || ''), String(field || '')) !== -1;
  }

  function clearPendingEdits() {
    pendingQueue = [];
  }

  /**
   * Flush all pending edits in strict user-edit order via the provided async commitFn.
   * Serializes concurrent flush calls so blur + immediate Save never race.
   */
  async function flushPendingEdits(commitFn) {
    if (typeof commitFn !== 'function') {
      return { ok: false, revision: lastCommittedRevision, error: 'Commit handler tidak tersedia.' };
    }

    // Serialize all waiting callers: loop until no other flush is in flight so
    // multiple waiters waking up from the same promise cannot start concurrent commits.
    while (inFlightFlush) {
      const prev = await inFlightFlush;
      if (pendingQueue.length === 0 && !prev?.superseded) {
        return prev;
      }
    }

    const batch = pendingQueue.map((item) => ({ ...item }));
    const batchMaxSeq = batch.length > 0 ? batch[batch.length - 1].seq : editSeq;

    const runFlush = async () => {
      try {
        const result = await commitFn(batch);

        // If a newer edit arrived while this commit was in flight, this response is
        // superseded: keep newer pending entries and do not treat this as final.
        if (editSeq > batchMaxSeq) {
          // Only drop entries that were NOT superseded by a newer edit on the same (lineId, field)
          pendingQueue = pendingQueue.filter((item) => item.seq > batchMaxSeq);
          return {
            ok: false,
            superseded: true,
            revision: result?.revision ?? lastCommittedRevision,
            errors: result?.errors ?? {},
          };
        }

        const ok = Boolean(result && result.ok);
        lastValidationOk = ok;
        if (result && typeof result.revision === 'number') {
          lastCommittedRevision = result.revision;
        }

        if (ok) {
          // Clear only entries up to batchMaxSeq
          pendingQueue = pendingQueue.filter((item) => item.seq > batchMaxSeq);
        }

        return {
          ok,
          superseded: false,
          revision: lastCommittedRevision,
          errors: result?.errors ?? {},
        };
      } catch (err) {
        lastValidationOk = false;
        return {
          ok: false,
          superseded: false,
          revision: lastCommittedRevision,
          error: err?.message || 'Gagal menerapkan perubahan keranjang.',
        };
      } finally {
        inFlightFlush = null;
      }
    };

    inFlightFlush = runFlush();
    return inFlightFlush;
  }

  /**
   * Coordinate Save: prevent duplicate submission, flush & validate all pending
   * child-cart edits first (re-flushing once if a newer edit landed during flight),
   * and invoke `submitFn(revision)` only when the cart is valid and settled.
   */
  async function coordinateSave({ commitFn, submitFn }) {
    if (isSaving) {
      return { submitted: false, reason: 'already_saving' };
    }

    isSaving = true;
    try {
      let flushResult = await flushPendingEdits(commitFn);

      // If a newer edit arrived while the first flush was in flight, flush the newer edit too.
      let guard = 0;
      while (flushResult.superseded && guard < 3) {
        guard += 1;
        flushResult = await flushPendingEdits(commitFn);
      }

      if (!flushResult.ok) {
        return {
          submitted: false,
          reason: flushResult.superseded ? 'superseded' : 'invalid_or_failed',
          result: flushResult,
        };
      }

      await submitFn(flushResult.revision);
      return {
        submitted: true,
        revision: flushResult.revision,
      };
    } finally {
      isSaving = false;
    }
  }

  function findCartWireComponent() {
    if (typeof document === 'undefined' || typeof window === 'undefined' || !window.Livewire) {
      return null;
    }
    const root = document.querySelector('[data-purchase-cart-root]');
    if (!root) return null;
    const wireId = root.getAttribute('wire:id') || root.closest('[wire\\:id]')?.getAttribute('wire:id');
    if (!wireId) return null;
    return window.Livewire.find(wireId) || null;
  }

  async function commitViaLivewire(batch) {
    const cartWire = findCartWireComponent();
    if (!cartWire) {
      return { ok: true, revision: null };
    }
    return await cartWire.commitPendingEdits(batch);
  }

  async function commitFieldOnInteraction(edit) {
    recordPendingEdit(edit);
    return flushPendingEdits(commitViaLivewire);
  }

  async function saveFormWithCartCommit(submitFn) {
    return coordinateSave({
      commitFn: commitViaLivewire,
      submitFn,
    });
  }

  function getState() {
    return {
      isSaving,
      editSeq,
      pendingCount: pendingQueue.length,
      lastCommittedRevision,
      lastValidationOk,
    };
  }

  function reset() {
    pendingQueue = [];
    editSeq = 0;
    inFlightFlush = null;
    isSaving = false;
    lastCommittedRevision = null;
    lastValidationOk = true;
  }

  return {
    recordPendingEdit,
    getPendingEdits,
    hasPendingEdits,
    hasPendingEdit,
    clearPendingEdits,
    flushPendingEdits,
    coordinateSave,
    commitFieldOnInteraction,
    saveFormWithCartCommit,
    getState,
    reset,
  };
}

export const purchaseCartCommitCoordinator = createPurchaseCartCommitCoordinator();

if (typeof window !== 'undefined') {
  window.purchaseCartCommitCoordinator = purchaseCartCommitCoordinator;
}

export default purchaseCartCommitCoordinator;
