<?php foreach ($adminLinks as $section => [$path, $label]): ?>
    <?php $isActive = $active === $section; ?>
    <a href="<?= esc(base_url($path), 'attr') ?>"
        class="rounded-md px-3 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-white <?= $isActive ? 'bg-slate-800 text-white' : 'text-slate-300 transition-colors hover:bg-slate-800 hover:text-white' ?>"
        <?= $isActive ? 'aria-current="page"' : '' ?>><?= esc($label) ?></a>
<?php endforeach; ?>
