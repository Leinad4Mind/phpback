<?php

namespace App\Controllers;

use App\Models\AppearanceAssetModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use DOMDocument;

class Appearance extends BaseController
{
    private const SETTINGS_URL = 'admin/system?tab=appearance';

    private const LOGO_MIMES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
    ];

    public function asset(string $kind): ResponseInterface
    {
        $assets = model(AppearanceAssetModel::class);
        $asset = $assets->isAvailable() ? $assets->find($kind) : null;
        if ($asset === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        // The framework builds its own header when global CSP is enabled.
        $csp = $this->response->getCSP();
        $csp->clearDirective('sandbox');
        $csp->addSandbox('', false);

        return $this->response
            ->setContentType($asset->mime, $kind === 'theme' ? 'UTF-8' : '')
            ->setHeader('Cache-Control', 'no-cache')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cross-Origin-Resource-Policy', 'same-origin')
            // SVGs are displayed as images. Sandbox direct navigation to uploaded assets too.
            ->setHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'")
            ->setBody(base64_decode($asset->content, true));
    }

    public function update(string $kind): ResponseInterface
    {
        $redirect = redirect()->to(self::SETTINGS_URL);
        $assets = model(AppearanceAssetModel::class);
        if (! $assets->isAvailable()) {
            return $redirect->with('appearanceError', 'error_appearance_upgrade');
        }

        try {
            if ($this->request->getPost('operation') === 'remove') {
                return $assets->delete($kind)
                    ? $redirect->with('appearanceStatus', 'message_appearance_reset')
                    : $redirect->with('appearanceError', 'error_appearance_save');
            }

            $file = $this->request->getFile('asset');
            $limit = $kind === 'logo' ? 1024 * 1024 : 128 * 1024;
            $error = $kind === 'logo' ? 'error_appearance_logo' : 'error_appearance_css';
            if ($file === null || ! $file->isValid() || $file->getSize() > $limit) {
                return $redirect->with('appearanceError', $error);
            }

            $content = file_get_contents($file->getTempName(), false, null, 0, $limit + 1);
            if ($content === false || $content === '' || strlen($content) > $limit) {
                return $redirect->with('appearanceError', $error);
            }

            $extension = strtolower($file->getClientExtension());
            $mime = $kind === 'logo'
                ? $this->logoMime($extension, $content)
                : ($extension === 'css' && trim($content) !== '' && ! str_contains($content, "\0")
                    && mb_check_encoding($content, 'UTF-8') ? 'text/css' : null);
            if ($mime === null) {
                return $redirect->with('appearanceError', $error);
            }

            if ($assets->saveAsset($kind, $mime, $content)) {
                return $redirect->with('appearanceStatus', 'message_appearance_saved');
            }
        } catch (DatabaseException) {
            log_message('error', 'Could not save the appearance asset {kind}.', ['kind' => $kind]);
        }

        return $redirect->with('appearanceError', 'error_appearance_save');
    }

    private function logoMime(string $extension, string $content): ?string
    {
        $mime = self::LOGO_MIMES[$extension] ?? null;
        if ($mime === null) {
            return null;
        }
        if ($extension !== 'svg') {
            $image = @getimagesizefromstring($content);
            return $image !== false && $image['mime'] === $mime ? $mime : null;
        }

        if (! class_exists(DOMDocument::class)) {
            return null;
        }

        $document = new DOMDocument();
        if (! $document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $document->doctype !== null
            || $document->documentElement?->localName !== 'svg'
            || $document->documentElement->namespaceURI !== 'http://www.w3.org/2000/svg') {
            return null;
        }

        return $mime;
    }
}
