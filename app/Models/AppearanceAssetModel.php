<?php

namespace App\Models;

use CodeIgniter\Model;

class AppearanceAssetModel extends Model
{
    protected $table = 'appearance_assets';
    protected $primaryKey = 'kind';
    protected $useAutoIncrement = false;
    protected $returnType = 'object';
    protected $allowedFields = ['kind', 'mime', 'content'];

    public function isAvailable(): bool
    {
        return $this->db->tableExists($this->table);
    }

    /** @return list<string> */
    public function activeKinds(): array
    {
        return $this->isAvailable() ? ($this->findColumn('kind') ?? []) : [];
    }

    public function saveAsset(string $kind, string $mime, string $content): bool
    {
        return $this->builder()->upsert([
            'kind' => $kind,
            'mime' => $mime,
            'content' => base64_encode($content),
        ]) !== false;
    }
}
