<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use ZipArchive;

class DocumentTextExtractor
{
    public function extract(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (in_array($extension, ['txt', 'csv'], true)) {
            return ['status' => 'ready', 'content' => mb_substr((string) file_get_contents($file->getRealPath()), 0, 30000)];
        }

        if ($extension === 'pdf') {
            try {
                $content = mb_substr((new \Smalot\PdfParser\Parser())->parseFile($file->getRealPath())->getText(), 0, 30000);

                return trim($content) === ''
                    ? ['status' => 'needs_text', 'content' => 'This PDF contains no extractable text. It may be scanned; provide an accessible text version.']
                    : ['status' => 'ready', 'content' => $content];
            } catch (\Throwable) {
                return ['status' => 'needs_text', 'content' => 'Text extraction failed. Provide an accessible text version of this document.'];
            }
        }

        if ($extension === 'docx') {
            return $this->extractDocx($file->getRealPath());
        }

        return ['status' => 'image_saved', 'content' => ''];
    }

    private function extractDocx(string $path): array
    {
        if (!class_exists(ZipArchive::class)) {
            return ['status' => 'needs_text', 'content' => 'DOCX extraction requires the PHP zip extension. You can save this document as PDF or TXT and upload it again.'];
        }

        $archive = new ZipArchive();
        if ($archive->open($path) !== true) {
            return ['status' => 'needs_text', 'content' => 'This DOCX file could not be opened. Save a clean copy or upload it as PDF or TXT.'];
        }

        try {
            $stat = $archive->statName('word/document.xml');
            if (!$stat || ($stat['size'] ?? 0) > 5_000_000) {
                return ['status' => 'needs_text', 'content' => 'The DOCX document is missing readable text or exceeds the extraction limit. Upload a smaller document.'];
            }

            $xml = $archive->getFromName('word/document.xml');
            if (!is_string($xml) || strlen($xml) > 5_000_000) {
                return ['status' => 'needs_text', 'content' => 'This DOCX file could not be safely read. Upload it as PDF or TXT.'];
            }

            $document = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOERROR | LIBXML_NOWARNING);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }

            if (!$loaded) {
                return ['status' => 'needs_text', 'content' => 'The DOCX content could not be parsed. Upload it as PDF or TXT.'];
            }

            $text = preg_replace('/\s+/u', ' ', $document->textContent ?? '');
            $text = mb_substr(trim((string) $text), 0, 30000);

            return $text === ''
                ? ['status' => 'needs_text', 'content' => 'This DOCX document contains no extractable text. Upload a readable copy.']
                : ['status' => 'ready', 'content' => $text];
        } finally {
            $archive->close();
        }
    }
}
