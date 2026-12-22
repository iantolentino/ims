<?php
// Decorative login background: warehouse rooflines (from the logo) over stocked shelving.
$blue = '#094bc1';
$green = '#00544e';
?>
<svg class="scene" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMax slice" aria-hidden="true" focusable="false">
  <g fill="none" stroke-width="2">
    <?php // Two layers of rooflines: [left, roof peak, half width, colour, opacity]
    foreach ([[-80,300,230,$green,.09],[250,430,200,$blue,.08],[560,360,250,$green,.06],[930,450,190,$blue,.08],[1190,280,240,$green,.09],
              [40,470,130,$blue,.12],[420,560,110,$green,.10],[760,540,140,$blue,.09],[1090,500,120,$green,.11],[1330,450,110,$blue,.12]] as [$x,$y,$half,$colour,$opacity]):
        $mid = $x + $half; $eave = $y + (int)($half * .6); $right = $x + 2 * $half; ?>
      <path stroke="<?= $colour ?>" opacity="<?= $opacity ?>" d="M<?= $x ?> 900V<?= $eave ?>L<?= $mid ?> <?= $y ?>L<?= $right ?> <?= $eave ?>V900M<?= $x + 26 ?> 900V<?= $eave + 14 ?>L<?= $mid ?> <?= $y + 30 ?>L<?= $right - 26 ?> <?= $eave + 14 ?>V900"/>
    <?php endforeach; ?>
  </g>
  <?php
  // Shelving bays with boxes. The fixed pattern keeps the picture the same on every load.
  $boxes = [[14,58,46],[78,44,62],[130,66,38]];
  foreach ([0, 230, 1000, 1230] as $bay => $left): ?>
    <g>
      <path fill="none" stroke="<?= $green ?>" stroke-width="4" opacity=".20" d="M<?= $left ?> 620V900M<?= $left + 210 ?> 620V900M<?= $left ?> 700H<?= $left + 210 ?>M<?= $left ?> 790H<?= $left + 210 ?>M<?= $left ?> 880H<?= $left + 210 ?>"/>
      <?php foreach ([700, 790, 880] as $level => $shelf): foreach ($boxes as $i => [$offset, $width, $height]):
          if (($bay + $level + $i) % 5 === 4) continue; // leave a few empty slots
          $w = $width; $h = $boxes[($i + $level + $bay) % 3][2]; $bx = $left + $offset; $by = $shelf - $h - 2;
          $colour = ($i + $level) % 2 ? $blue : $green; ?>
        <rect x="<?= $bx ?>" y="<?= $by ?>" width="<?= $w ?>" height="<?= $h ?>" rx="3" fill="<?= $colour ?>" opacity=".09"/>
        <path fill="none" stroke="<?= $colour ?>" stroke-width="2" opacity=".18" d="M<?= $bx ?> <?= $by ?>h<?= $w ?>v<?= $h ?>h-<?= $w ?>zM<?= $bx + (int)($w / 2) - 7 ?> <?= $by ?>v14h14v-14"/>
      <?php endforeach; endforeach; ?>
    </g>
  <?php endforeach; ?>
  <path stroke="<?= $green ?>" stroke-width="3" opacity=".22" d="M0 898H1440"/>
</svg>
