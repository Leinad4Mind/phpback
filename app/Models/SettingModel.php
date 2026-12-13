<?php

namespace App\Models;

use CodeIgniter\Model;

class SettingModel extends Model
{
    /**
     * Credentials for outside services. Only the founder account sees or
     * changes them; other administrators manage the remaining settings.
     */
    public const FOUNDER_ONLY = [
        'smtp-host', 'smtp-port', 'smtp-user', 'smtp-pass',
        'google_client_id', 'google_client_secret',
        'recaptchapublic', 'recaptchaprivate',
    ];

    protected $table         = 'settings';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['name', 'value'];

    /** @var array<string, mixed> */
    private array $cache = [];

    /**
     * Returns a setting value by name, or false when not set.
     */
    public function get(string $name)
    {
        if (array_key_exists($name, $this->cache)) {
            return $this->cache[$name];
        }

        $row = $this->where('name', $name)->first();

        return $this->cache[$name] = $row->value ?? false;
    }

    /**
     * @return list<object>
     */
    public function all(): array
    {
        return $this->orderBy('id', 'ASC')->findAll();
    }

    public function updateValue(int $id, ?string $value): bool
    {
        $this->cache = [];

        return $this->update($id, ['value' => $value]);
    }

    /** The name mail is sent under: the site's own title, so messages never mention the software. */
    public function senderName(): string
    {
        $title = trim(preg_replace('/[\r\n]+/', ' ', (string) $this->get('title')));

        return $title !== '' ? $title : 'PHPBack';
    }

    /**
     * Builds a CodeIgniter 4 email configuration array from stored settings.
     *
     * @return array<string, mixed>
     */
    public function emailConfig(): array
    {
        return [
            'protocol'    => 'smtp',
            'SMTPHost'    => (string) $this->get('smtp-host'),
            'SMTPPort'    => (int) ($this->get('smtp-port') ?: 25),
            // Port 465 expects TLS from the first byte; the other ports upgrade with STARTTLS.
            'SMTPCrypto'  => (int) $this->get('smtp-port') === 465 ? 'ssl' : 'tls',
            'SMTPUser'    => (string) $this->get('smtp-user'),
            'SMTPPass'    => (string) $this->get('smtp-pass'),
            'SMTPTimeout' => 7,
            'charset'     => 'utf-8',
            'newline'     => "\r\n",
            'mailType'    => 'text',
            'wordWrap'    => true,
        ];
    }
}
