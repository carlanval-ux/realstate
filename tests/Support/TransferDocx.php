<?php

declare(strict_types=1);

namespace Tests\Support;

use ZipArchive;

/** The smallest Word document there can be, one paragraph for each text. */
final class TransferDocx
{
    /**
     * @param  list<string>  $texts
     * @param  array<string, string>  $files  other files inside, or instead of its own
     */
    public static function make(array $texts, array $files = []): string
    {
        $body = implode('', array_map(fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'.$text.'</w:t></w:r></w:p>', $texts));
        $files += [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>',
        ];
        $tmp = (string) tempnam(sys_get_temp_dir(), 'docx-');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        unlink($tmp);

        return $bytes;
    }

    /** One of its files, as it is inside. */
    public static function read(string $docx, string $name = 'word/document.xml'): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'docx-');
        file_put_contents($tmp, $docx);
        $zip = new ZipArchive();
        $zip->open($tmp);
        $content = (string) $zip->getFromName($name);
        $zip->close();
        unlink($tmp);

        return $content;
    }
}
