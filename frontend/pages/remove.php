<?php // Settings, People who left and Accounts: remove a name, and choose the notes that mean this person. ?>
    <dialog id="remove-dialog" aria-labelledby="remove-title"<?= $refused === 'remove' ? ' data-open' : '' ?>>
      <h2 id="remove-title">Remove name</h2><p class="muted" data-who></p>
      <?= $reason('remove') ?>
      <form method="post" class="dialog-form">
        <?= csrfField() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= esc($typed('remove', 'id')) ?>"><input type="hidden" name="was" value="<?= esc($typed('remove', 'was')) ?>">
        <p>The name becomes “Removed person” in records, notes and history. This cannot be undone.</p>
        <label class="field">Nicknames or other spellings (optional)<input name="spellings" maxlength="500" value="<?= esc($typed('remove', 'spellings')) ?>"><small class="muted">Put commas between them. You choose which notes to change.</small></label>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button danger">Remove name</button></div>
      </form>
    </dialog>
  <?php if ($review): ?>
    <dialog id="notes-dialog" aria-labelledby="notes-title" data-open>
      <h2 id="notes-title">Which notes mean <?= esc($review['name']) ?>?</h2>
      <form method="post" class="dialog-form">
        <?= csrfField() ?><input type="hidden" name="action" value="remove">
        <?php foreach (['id', 'was', 'spellings', 'after'] as $key): ?><input type="hidden" name="<?= $key ?>" value="<?= esc($review[$key]) ?>"><?php endforeach; ?>
        <p>These may mean somebody else, so the name is not removed yet. Tick the ones about this person. Notes in history cannot be changed later.</p>
        <div class="notes" tabindex="0" role="group" aria-label="Notes">
          <?php foreach ($review['notes'] as $note): ?><label class="check"><input type="checkbox" name="notes[]" value="<?= $note['key'] ?>"><span><strong><?= esc($note['title']) ?></strong> <small class="muted"><?= esc($note['place']) ?></small> <?= esc($note['text']) ?></span></label>
          <?php endforeach; ?>
        </div>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button danger"><?= $review['more'] ? 'Change ticked and show more' : 'Change ticked and remove name' ?></button></div>
      </form>
    </dialog>
  <?php endif; ?>
