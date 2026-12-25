<?php // Settings, People who left: the rows of the table. ?>
        <thead><tr><th>Name</th><th>Reason</th><th>Last day</th><th>Still has</th><th>Name can be removed</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($people as $person): $id = $person['id']; $label = esc($person['label']); $ready = today() >= $person['removable_from']; ?>
          <tr<?= rowData($person['left_on'], $id, $person['label'], $person['left_reason'], niceDate($person['left_on'])) ?>>
            <td class="stacked"><strong><?= $label ?></strong><?php if ($person['account'] !== ''): ?><span class="warn">Active account: <?= esc($person['account']) ?></span><?php endif; ?></td>
            <td><?= esc($person['left_reason']) ?></td>
            <td><?= niceDate($person['left_on']) ?></td>
            <td><?php foreach ($person['assets'] as $asset): ?><a href="index.php?page=assets&amp;view=<?= $asset['id'] ?>"><?= esc($asset['name'] . ' (' . $asset['asset_code'] . ')') ?></a><br><?php endforeach; ?><?= $person['assets'] ? '' : 'Nothing' ?></td>
            <td><?= !$ready ? 'From ' . niceDate($person['removable_from']) : ($person['assets'] ? 'After their assets are back' : badge('Can be removed')) ?></td>
            <td class="rowtools"><div class="row-actions">
              <button type="button" class="icon-button" data-dialog="change-left-dialog" data-id="<?= $id ?>" data-name="<?= $label ?>" data-values="<?= esc(json_encode(['was' => $person['stamp'], 'reason' => $person['left_reason'], 'left_on' => $person['left_on']])) ?>" data-tip="Edit" aria-label="Edit: <?= $label ?>"><?= icon('edit') ?></button>
              <form method="post" data-confirm="Undo this for <?= $label ?>? The reason and last day are cleared." data-confirm-button="Undo"><?= csrfField() ?><input type="hidden" name="action" value="back"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="was" value="<?= $person['stamp'] ?>"><button class="icon-button" data-tip="Undo, they did not leave" aria-label="Undo, they did not leave: <?= $label ?>"><?= icon('return') ?></button></form>
              <?php if ($ready && !$person['assets']): ?><button type="button" class="icon-button delete" data-dialog="remove-dialog" data-id="<?= $id ?>" data-name="<?= $label . esc($person['merged'] ? ', and these names merged into it: ' . implode(', ', $person['merged']) : '') ?>" data-values="<?= esc(json_encode(['was' => $person['stamp']])) ?>" data-tip="Remove person" aria-label="Remove person: <?= $label ?>"><?= icon('person') ?></button><?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
