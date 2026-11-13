<?php

namespace Modules\EducationLectures\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Files teachers and students upload (lectures, homework, submissions):
 * PDF, images, Word and PowerPoint, recognised by their content (never the
 * name or what the browser said), up to a size; kept on the private disk
 * under the institution with a safe name to show.
 */
class Uploads
{
    /** Content types a file may have (by what the file is, not its name). */
    public const MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    /**
     * Check and store a file in a folder (the caller names it under the institution).
     *
     * @return array{name: string, mime: string, size_bytes: int, path: string, checksum: string}
     */
    public function store(string $directory, UploadedFile $upload, int $maxKb): array
    {
        if ($upload->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('education_lectures::lectures.validation.file_size', ['max' => intdiv($maxKb, 1024) ?: 1])]);
        }
        $mime = $this->contentType($upload);
        if ($mime === null) {
            throw ValidationException::withMessages(['file' => __('education_lectures::lectures.validation.file_type')]);
        }

        $path = $upload->storeAs($directory, Str::ulid().'.'.self::MIME_TYPES[$mime], 'local');
        // A safe name to show and download under (any script with its vowel signs, no path or quote).
        $name = Str::limit(trim(preg_replace('/[^\pL\pM\pN ._()-]+/u', '_', pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME))) ?: 'file', 120, '').'.'.self::MIME_TYPES[$mime];

        return ['name' => $name, 'mime' => $mime, 'size_bytes' => (int) $upload->getSize(), 'path' => (string) $path, 'checksum' => hash_file('sha256', $upload->getRealPath())];
    }

    /**
     * What the file is, from its content: Word and PowerPoint files are zip
     * archives, recognised by the parts inside them. Null for anything else.
     */
    private function contentType(UploadedFile $upload): ?string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (isset(self::MIME_TYPES[$mime]) && ! in_array(self::MIME_TYPES[$mime], ['docx', 'pptx'], true)) {
            return $mime;
        }
        if (! in_array($mime, ['application/zip', 'application/octet-stream', ...array_keys(array_filter(self::MIME_TYPES, fn (string $ext) => in_array($ext, ['docx', 'pptx'], true)))], true)) {
            return null;
        }
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath(), ZipArchive::RDONLY) !== true) {
            return null;
        }
        $types = $zip->locateName('[Content_Types].xml') !== false;
        $kind = match (true) {
            $types && $zip->locateName('word/document.xml') !== false => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $types && $zip->locateName('ppt/presentation.xml') !== false => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            default => null,
        };
        $zip->close();

        return $kind;
    }
}
