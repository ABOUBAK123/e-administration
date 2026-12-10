<?php

namespace App\Services;

/**
 * Lit la taille réelle de la page (en points) d'un DOCX, afin de positionner
 * correctement le QR code sur les documents en mode paysage.
 */
class DocxPageSize
{
    public const A4_WIDTH_PT = 595.28;
    public const A4_HEIGHT_PT = 841.89;

    /** @return array{0: float, 1: float} [largeur, hauteur] en points */
    public static function fromFile(string $absPath): array
    {
        if (!class_exists('ZipArchive')) {
            return [self::A4_WIDTH_PT, self::A4_HEIGHT_PT];
        }
        $zip = new \ZipArchive();
        if ($zip->open($absPath) !== true) {
            return [self::A4_WIDTH_PT, self::A4_HEIGHT_PT];
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return self::fromXml(is_string($xml) ? $xml : '');
    }

    /** @return array{0: float, 1: float} */
    public static function fromXml(string $docXml): array
    {
        // Dernier <w:pgSz> = section principale du document.
        if ($docXml !== '' && preg_match_all('/<w:pgSz\b[^>]*>/', $docXml, $m) && !empty($m[0])) {
            $tag = end($m[0]);
            $w = preg_match('/w:w="(\d+)"/', $tag, $mw) ? (int) $mw[1] : 0;
            $h = preg_match('/w:h="(\d+)"/', $tag, $mh) ? (int) $mh[1] : 0;
            if ($w > 0 && $h > 0) {
                if (stripos($tag, 'w:orient="landscape"') !== false && $w < $h) {
                    [$w, $h] = [$h, $w];
                }
                return [$w / 20, $h / 20]; // twips -> points
            }
        }

        return [self::A4_WIDTH_PT, self::A4_HEIGHT_PT];
    }
}
