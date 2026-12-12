<?php if (is_admin(3) && (int) $account->id > \App\Models\UserModel::FOUNDER_ID): ?>
    <div class="inline-flex" data-vue-component="ConfirmActionIsland" data-props="<?= esc(json_encode([
        'triggerText' => $lang['label_delete_account'],
        'triggerClass' => 'inline-flex items-center justify-center rounded-md border border-destructive/20 px-3 text-xs font-medium text-destructive hover:bg-destructive/10 focus-visible:outline-2 focus-visible:outline-offset-2 h-8 whitespace-nowrap',
        'title' => $lang['label_delete_account'],
        'description' => sprintf($lang['text_confirm_delete_account'], $account->name, (int) $account->id),
        'confirmText' => $lang['label_delete_account'],
        'cancelText' => $lang['label_cancel'],
        'actionUrl' => base_url('adminaction/deleteuser'),
        'csrfName' => csrf_token(),
        'csrfHash' => csrf_hash(),
        'payload' => ['id' => (int) $account->id],
    ]), 'attr') ?>"></div>
<?php endif; ?>
