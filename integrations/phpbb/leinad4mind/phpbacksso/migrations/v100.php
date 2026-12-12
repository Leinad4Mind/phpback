<?php

namespace leinad4mind\phpbacksso\migrations;

class v100 extends \phpbb\db\migration\migration
{
    public function update_schema()
    {
        return ['add_tables' => [
            $this->table_prefix . 'phpback_codes' => [
                'COLUMNS' => [
                    'code_hash' => ['CHAR:64', ''],
                    'challenge' => ['CHAR:43', ''],
                    'user_id' => ['UINT', 0],
                    'expires' => ['TIMESTAMP', 0],
                ],
                'PRIMARY_KEY' => 'code_hash',
                'KEYS' => ['phpback_exp' => ['INDEX', 'expires']],
            ],
        ]];
    }

    public function revert_schema()
    {
        return ['drop_tables' => [$this->table_prefix . 'phpback_codes']];
    }
}
