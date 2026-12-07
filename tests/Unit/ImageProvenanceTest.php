<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\ImageGeneration\Bridge\ResultConverter;
use AiConnect\ImageGeneration\ImageProvenance;
use PHPUnit\Framework\TestCase;

/**
 * The machine-readable AI marking: that it arrives, that the picture is still a picture afterwards,
 * and that a picture which already carries a marking of its own is left alone.
 *
 * The fixtures are 2x2 pictures written by GD, small enough to live in the file.
 */
final class ImageProvenanceTest extends TestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=';

    private const string JPEG = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A+f6KKKAP/9k=';

    public function testAPngIsMarkedAndStaysAPng(): void
    {
        $marked = ImageProvenance::mark(base64_decode(self::PNG), 'test-model', 'Mit KI erzeugt (test)');

        self::assertNotNull($marked);
        self::assertTrue(ImageProvenance::isMarked($marked));
        self::assertSame('image/png', ResultConverter::sniffMimeType($marked));
        self::assertValidPngChunks($marked);
        self::assertDecodes($marked);
    }

    public function testAJpegIsMarkedAfterItsJfifSegmentAndStaysAJpeg(): void
    {
        $original = base64_decode(self::JPEG);
        $marked = ImageProvenance::mark($original, 'test-model', 'Generated with AI (test)');

        self::assertNotNull($marked);
        self::assertTrue(ImageProvenance::isMarked($marked));
        self::assertSame('image/jpeg', ResultConverter::sniffMimeType($marked));
        // SOI, then the JFIF APP0 exactly where it was, then our APP1.
        self::assertSame(substr($original, 0, 20), substr($marked, 0, 20));
        self::assertSame("\xFF\xE1", substr($marked, 20, 2));
        self::assertDecodes($marked);
    }

    public function testAPictureThatAlreadyCarriesXmpIsLeftAlone(): void
    {
        $once = ImageProvenance::mark(base64_decode(self::PNG), 'a', 'a');

        self::assertNull(ImageProvenance::mark($once, 'b', 'b'));
        self::assertNull(ImageProvenance::mark(ImageProvenance::mark(base64_decode(self::JPEG), 'a', 'a'), 'b', 'b'));
    }

    /**
     * Inserting a chunk in front of a C2PA manifest would move the bytes its hash covers.
     */
    public function testAPngWithAC2paManifestIsLeftAlone(): void
    {
        $png = base64_decode(self::PNG);
        $ihdr_end = 8 + 8 + 13 + 4;
        $data = 'manifest';
        $cabx = pack('N', strlen($data)) . 'caBX' . $data . pack('N', crc32('caBX' . $data));

        self::assertNull(ImageProvenance::mark(substr($png, 0, $ihdr_end) . $cabx . substr($png, $ihdr_end), 'a', 'a'));
    }

    public function testAnythingButPngAndJpegIsNotMarked(): void
    {
        self::assertNull(ImageProvenance::mark('RIFF____WEBPVP8 ', 'a', 'a'));
        self::assertNull(ImageProvenance::mark('not a picture', 'a', 'a'));
    }

    public function testTheCreditIsEscaped(): void
    {
        $packet = ImageProvenance::xmpPacket('m', 'a "quoted" <credit> & more');

        self::assertStringContainsString('a &quot;quoted&quot; &lt;credit&gt; &amp; more', $packet);
        self::assertNotFalse(simplexml_load_string(preg_replace('/<\?xpacket[^>]*\?>/', '', $packet)));
    }

    private static function assertValidPngChunks(string $png): void
    {
        $offset = 8;

        while ($offset < strlen($png)) {
            $length = unpack('N', substr($png, $offset, 4))[1];
            $type = substr($png, $offset + 4, 4);
            $data = substr($png, $offset + 8, $length);
            $crc = unpack('N', substr($png, $offset + 8 + $length, 4))[1];

            self::assertSame(crc32($type . $data), $crc, 'CRC of chunk ' . $type);

            $offset += 12 + $length;
        }

        self::assertSame(strlen($png), $offset);
    }

    private static function assertDecodes(string $bytes): void
    {
        if (!function_exists('imagecreatefromstring')) {
            self::assertNotFalse(getimagesizefromstring($bytes));
            return;
        }

        self::assertNotFalse(@imagecreatefromstring($bytes));
    }
}
