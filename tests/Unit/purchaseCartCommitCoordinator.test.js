import assert from 'node:assert/strict';
import test from 'node:test';
import { createPurchaseCartCommitCoordinator } from '../../resources/js/purchaseCartCommitCoordinator.js';

test('save awaits pending edit commit before submitting with returned revision', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  const events = [];

  coordinator.recordPendingEdit({
    lineId: 'line-1',
    rowId: 'row-1',
    productId: 10,
    field: 'unit_price',
    value: '2185000',
  });

  const outcome = await coordinator.coordinateSave({
    commitFn: async (batch) => {
      events.push(['commit_start', batch]);
      await new Promise((r) => setTimeout(r, 20));
      events.push(['commit_end']);
      return { ok: true, revision: 5, errors: {} };
    },
    submitFn: async (revision) => {
      events.push(['submit', revision]);
    },
  });

  assert.equal(outcome.submitted, true);
  assert.equal(outcome.revision, 5);
  assert.deepEqual(events.map((e) => e[0]), ['commit_start', 'commit_end', 'submit']);
  assert.equal(events[2][1], 5);
  assert.equal(coordinator.hasPendingEdits(), false);
});

test('alternating price-total-price edits preserve chronological order so final edit wins', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'unit_price', value: '2000000' });
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'line_total', value: '6555000' });
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'unit_price', value: '2185000' });

  let committedBatch = null;
  await coordinator.flushPendingEdits(async (batch) => {
    committedBatch = batch;
    return { ok: true, revision: 3 };
  });

  assert.equal(committedBatch.length, 2);
  assert.equal(committedBatch[0].field, 'line_total');
  assert.equal(committedBatch[1].field, 'unit_price');
  assert.equal(committedBatch[1].value, '2185000');
});

test('invalid pending input blocks save and retains pending state', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'unit_price', value: 'abc' });

  let submitted = false;
  const outcome = await coordinator.coordinateSave({
    commitFn: async () => ({ ok: false, revision: 2, errors: { 'line-1': { field: 'unit_price', message: 'Invalid' } } }),
    submitFn: async () => { submitted = true; },
  });

  assert.equal(outcome.submitted, false);
  assert.equal(outcome.reason, 'invalid_or_failed');
  assert.equal(submitted, false);
  assert.equal(coordinator.hasPendingEdits(), true);
});

test('interrupted or failed commit blocks save without submitting stale money', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'line_total', value: '6555000' });

  let submitted = false;
  const outcome = await coordinator.coordinateSave({
    commitFn: async () => { throw new Error('Network error'); },
    submitFn: async () => { submitted = true; },
  });

  assert.equal(outcome.submitted, false);
  assert.equal(submitted, false);
});

test('duplicate save clicks while saving are ignored', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  let submitCalls = 0;

  const first = coordinator.coordinateSave({
    commitFn: async () => {
      await new Promise((r) => setTimeout(r, 30));
      return { ok: true, revision: 7 };
    },
    submitFn: async () => {
      submitCalls += 1;
      await new Promise((r) => setTimeout(r, 20));
    },
  });

  const second = await coordinator.coordinateSave({
    commitFn: async () => ({ ok: true, revision: 8 }),
    submitFn: async () => { submitCalls += 1; },
  });

  const firstResult = await first;
  assert.equal(firstResult.submitted, true);
  assert.equal(second.submitted, false);
  assert.equal(second.reason, 'already_saving');
  assert.equal(submitCalls, 1);
});

test('superseded slow response cannot clear newer edit or re-enable invalid save', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'unit_price', value: '2185000' });

  let resolveFirstCommit;
  const firstFlushPromise = coordinator.flushPendingEdits(() => new Promise((resolve) => {
    resolveFirstCommit = resolve;
  }));

  // While first commit is still in flight, user enters an invalid newer edit
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 10, field: 'unit_price', value: '-50' });

  // First slow response resolves ok: true, but must be treated as superseded
  resolveFirstCommit({ ok: true, revision: 2 });
  const firstResult = await firstFlushPromise;

  assert.equal(firstResult.superseded, true);
  assert.equal(firstResult.ok, false);
  assert.equal(coordinator.hasPendingEdits(), true);
  assert.equal(coordinator.getPendingEdits()[0].value, '-50');
});

test('blur plus Save during an outstanding commit serializes waiters with zero concurrent commits', async () => {
  const coordinator = createPurchaseCartCommitCoordinator();
  const committedBatches = [];
  let activeCommits = 0;
  let maxConcurrent = 0;
  let revisionCounter = 1;
  let releaseFirst;

  const commitFn = async (batch) => {
    activeCommits += 1;
    maxConcurrent = Math.max(maxConcurrent, activeCommits);
    committedBatches.push(batch.map((item) => item.value));

    if (committedBatches.length === 1) {
      await new Promise((resolve) => {
        releaseFirst = resolve;
      });
    } else {
      await new Promise((resolve) => setTimeout(resolve, 10));
    }

    activeCommits -= 1;
    revisionCounter += 1;
    return { ok: true, revision: revisionCounter, errors: {} };
  };

  // Start first commit with value '10'
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 1, field: 'unit_price', value: '10' });
  const firstFlush = coordinator.flushPendingEdits(commitFn);

  // While first commit is still in flight, user enters '20' and triggers blur + immediate Save
  coordinator.recordPendingEdit({ lineId: 'line-1', rowId: 'row-1', productId: 1, field: 'unit_price', value: '20' });
  const blurFlush = coordinator.flushPendingEdits(commitFn);
  let submittedRevision = null;
  const savePromise = coordinator.coordinateSave({
    commitFn,
    submitFn: async (rev) => {
      submittedRevision = rev;
    },
  });

  // Release the first in-flight commit
  releaseFirst();

  const [, blurResult, saveResult] = await Promise.all([firstFlush, blurFlush, savePromise]);

  assert.equal(maxConcurrent, 1, 'Commits must never run concurrently');
  assert.deepEqual(committedBatches, [['10'], ['20']]);
  assert.equal(blurResult.ok, true);
  assert.equal(saveResult.submitted, true);
  assert.equal(submittedRevision, revisionCounter);
});
