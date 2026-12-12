<?= $this->extend('templates/layout') ?>
<?= $this->section('content') ?>

<div class="mx-auto mb-8 max-w-2xl rounded-lg border bg-card p-6 text-card-foreground shadow-sm">
    <h2 class="mb-6 text-2xl font-bold"><?= esc($lang['label_edit_idea']) ?></h2>

    <?php if ($error = session('ideaEditError')): ?>
        <p role="alert" class="mb-6 rounded-md border border-destructive/20 bg-destructive/10 p-4 text-sm text-destructive">
            <?= esc($lang[$error] ?? $lang['error_request_failed']) ?>
        </p>
    <?php endif; ?>

    <form method="post" action="<?= esc(site_url('action/editidea/' . $idea->id), 'attr') ?>" class="space-y-6">
        <?= csrf_field() ?>
        <input type="hidden" name="version" value="<?= esc($ideaVersion, 'attr') ?>">

        <div class="space-y-2">
            <label for="edit-idea-title" class="text-sm font-medium"><?= esc($lang['label_idea_title']) ?></label>
            <input id="edit-idea-title" type="text" name="title" value="<?= esc($editTitle, 'attr') ?>" minlength="9" maxlength="100"
                class="h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
        </div>

        <div class="space-y-2" role="group" aria-labelledby="edit-idea-description-label">
            <span id="edit-idea-description-label" class="text-sm font-medium"><?= esc($lang['label_description']) ?></span>
            <div data-vue-component="WysiwygEditorIsland" data-props="<?= esc(json_encode([
                'name' => 'description',
                'labelledBy' => 'edit-idea-description-label',
                'initialContent' => $editDescription,
            ]), 'attr') ?>">
                <textarea name="description" rows="6" aria-labelledby="edit-idea-description-label"
                    class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"><?= esc($editDescription) ?></textarea>
            </div>
        </div>

        <div class="flex flex-wrap gap-3">
            <button type="submit" class="h-10 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <?= esc($lang['label_save_changes']) ?>
            </button>
            <a href="<?= esc($idea->url, 'attr') ?>" class="inline-flex h-10 items-center rounded-md border border-input px-4 text-sm font-medium hover:bg-accent hover:text-accent-foreground">
                <?= esc($lang['label_cancel']) ?>
            </a>
        </div>
    </form>
</div>

<?= $this->endSection() ?>
