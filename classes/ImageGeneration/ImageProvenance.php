<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

/**
 * Writes the machine-readable "made by AI" marking into a PNG or JPEG: an XMP packet carrying the
 * IPTC digital source type `trainedAlgorithmicMedia`, which is the vocabulary the EU Code of
 * Practice on marking AI-generated content (July 2026) refers to and what image platforms and
 * search engines already read.
 *
 * Plain PHP, no image library: the packet goes into an `iTXt` chunk right after the PNG header,
 * or into an `APP1` segment right after the JPEG start marker (and after a JFIF `APP0`, which
 * readers expect first). The pixels are not touched and the picture is not re-encoded.
 *
 * Three cases are left alone and reported as unmarked rather than forced:
 *
 * - **A file that already carries XMP.** The provider's marking is kept rather than overwritten.
 * - **A file that carries a C2PA manifest** (`caBX` in PNG, `APP11` in JPEG). Inserting a chunk in
 *   front of it moves the bytes the manifest's hash covers and would break the stronger marking
 *   in order to add the weaker one.
 * - **Anything that is not PNG or JPEG.** That is why no catalogue offers WebP.
 *
 * Pure on purpose, so `tests/Unit/ImageProvenanceTest.php` can exercise it without ILIAS.
 */
final class ImageProvenance
{
    public const string DIGITAL_SOURCE_TYPE = 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
    private const string PNG_XMP_KEYWORD = 'XML:com.adobe.xmp';
    private const string JPEG_XMP_NAMESPACE = "http://ns.adobe.com/xap/1.0/\0";

    /**
     * The bytes with the marking written in, or null when they could not or should not be marked
     * (see the class comment). Null is not an error: the caller hands the picture out unmarked
     * and says so on `GeneratedImage::$marked`.
     */
    public static function mark(string $bytes, string $model, string $credit): ?string
    {
        $packet = self::xmpPacket($model, $credit);

        if (str_starts_with($bytes, self::PNG_SIGNATURE)) {
            return self::markPng($bytes, $packet);
        }

        if (str_starts_with($bytes, "\xFF\xD8")) {
            return self::markJpeg($bytes, $packet);
        }

        return null;
    }

    /**
     * Whether the bytes carry the marking this class writes - for the manual script and the unit
     * test, which have to prove that it arrived.
     */
    public static function isMarked(string $bytes): bool
    {
        return str_contains($bytes, self::DIGITAL_SOURCE_TYPE);
    }

    public static function xmpPacket(string $model, string $credit): string
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xpacket begin="' . "\u{FEFF}" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
            . '<x:xmpmeta xmlns:x="adobe:ns:meta/">'
            . '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description rdf:about=""'
            . ' xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"'
            . ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
            . ' xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
            . ' Iptc4xmpExt:DigitalSourceType="' . self::DIGITAL_SOURCE_TYPE . '"'
            . ' photoshop:Credit="' . $escape($credit) . '"'
            . ' xmp:CreatorTool="' . $escape('ILIAS AiConnect, ' . $model) . '"/>'
            . '</rdf:RDF>'
            . '</x:xmpmeta>'
            . '<?xpacket end="r"?>';
    }

    private static function markPng(string $bytes, string $packet): ?string
    {
        $offset = strlen(self::PNG_SIGNATURE);
        $length = strlen($bytes);
        $after_header = null;

        // Walk the chunks once: find the end of IHDR, and refuse if XMP or C2PA is already there.
        while ($offset + 12 <= $length) {
            $chunk_length = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            $data_start = $offset + 8;

            if ($type === 'caBX') {
                return null;
            }

            if ($type === 'iTXt' && str_starts_with(substr($bytes, $data_start, strlen(self::PNG_XMP_KEYWORD) + 1), self::PNG_XMP_KEYWORD . "\0")) {
                return null;
            }

            $next = $data_start + $chunk_length + 4;

            if ($type === 'IHDR') {
                $after_header = $next;
            }

            if ($type === 'IEND' || $next > $length) {
                break;
            }

            $offset = $next;
        }

        if ($after_header === null) {
            return null;
        }

        // iTXt: keyword, NUL, compression flag 0, compression method 0, empty language tag and
        // empty translated keyword (each NUL-terminated), then the text itself.
        $data = self::PNG_XMP_KEYWORD . "\0" . "\0" . "\0" . "\0" . "\0" . $packet;
        $chunk = pack('N', strlen($data)) . 'iTXt' . $data . pack('N', crc32('iTXt' . $data));

        return substr($bytes, 0, $after_header) . $chunk . substr($bytes, $after_header);
    }

    private static function markJpeg(string $bytes, string $packet): ?string
    {
        $payload = self::JPEG_XMP_NAMESPACE . $packet;

        // A segment length is two bytes and counts itself.
        if (strlen($payload) + 2 > 0xFFFF) {
            return null;
        }

        $length = strlen($bytes);
        $offset = 2;
        $insert_at = 2;

        // Walk the marker segments up to the start of scan: note where APP0 ends, and refuse if
        // XMP (APP1 with the Adobe namespace) or C2PA (APP11) is already there.
        while ($offset + 4 <= $length && $bytes[$offset] === "\xFF") {
            $marker = ord($bytes[$offset + 1]);

            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }

            $segment_length = unpack('n', substr($bytes, $offset + 2, 2))[1];

            if ($marker === 0xEB) {
                return null;
            }

            if ($marker === 0xE1 && substr($bytes, $offset + 4, strlen(self::JPEG_XMP_NAMESPACE)) === self::JPEG_XMP_NAMESPACE) {
                return null;
            }

            $next = $offset + 2 + $segment_length;

            if ($marker === 0xE0 && $offset === 2) {
                $insert_at = $next;
            }

            $offset = $next;
        }

        $segment = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        return substr($bytes, 0, $insert_at) . $segment . substr($bytes, $insert_at);
    }
}
