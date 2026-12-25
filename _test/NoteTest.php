<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\plugin\eniglore\Note;
use dokuwiki\plugin\eniglore\Outcome;
use DokuWikiTest;

/**
 * Page names and page text
 *
 * @group plugin_eniglore
 * @group plugins
 */
class NoteTest extends DokuWikiTest
{
    public function testKeyBecomesPage(): void
    {
        $this->assertSame('rag:claude-code:apt-pinning', Note::pageId('rag', 'claude-code/apt-pinning'));
        $this->assertSame('team:notes:a_b.c', Note::pageId('team:notes', 'a_b.c'));
    }

    public static function badKeys(): array
    {
        return array_map(static fn($key) => [$key], [
            '', 'Upper', 'a b', 'a:b', '/a', 'a/', 'a//b', 'a/../b', './a', "a\n", 'ä',
            'a/_b', '-a', 'a.', str_repeat('a', 129), 7, null, ['a'],
        ]);
    }

    /** @dataProvider badKeys */
    public function testBadKey($key): void
    {
        $this->expectException(Outcome::class);
        Note::pageId('rag', $key);
    }

    public function testText(): void
    {
        $this->assertSame(
            "<!DOCTYPE markdown>\n# A title\n\nOne\nTwo\nThree\n",
            Note::text('A title', "One\r\nTwo\rThree\n\n\n", '')
        );
        $this->assertSame(
            "<!DOCTYPE markdown>\n# A title\n\nOne\n\n---\nSource: https://example.org/x\n",
            Note::text('A title', 'One', 'https://example.org/x')
        );
    }

    public function testCopiedFrameIsRemoved(): void
    {
        foreach (['', 'src/a.md'] as $source) {
            $text = Note::text('A title', "Body\n\n# Part\n\nMore", $source);
            $this->assertSame($text, Note::text('A title', $text, $source));
        }
        // another title stays in the content
        $this->assertSame(
            "<!DOCTYPE markdown>\n# New\n\n# Old\n\nBody\n",
            Note::text('New', "<!DOCTYPE markdown>\n# Old\n\nBody\n", '')
        );
        // a rule in the middle is content
        $this->assertStringContainsString("A\n\n---\nSource: x\n\nB\n", Note::text('T', "A\n\n---\nSource: x\n\nB", ''));
    }

    public function testManyBlankLines(): void
    {
        $content = 'a' . str_repeat("\n", 60000) . 'b';
        $start = getrusage(); // not the clock: another program may be busy
        $this->assertSame("<!DOCTYPE markdown>\n# T\n\n$content\n", Note::text('T', $content, ''));
        $end = getrusage();
        $this->assertLessThan(1, $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec']
            + ($end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6);
    }

    public function testFrameAloneIsNoContent(): void
    {
        $this->expectException(Outcome::class);
        Note::text('A title', "<!DOCTYPE markdown>\n# A title\n\n", '');
    }

    public function testHeadingAndFormat(): void
    {
        $text = Note::text('A title', 'Body', '');
        $this->assertSame('markdown', Note::format($text));
        $this->assertSame('A title', Note::heading($text));
        $this->assertSame('dokuwiki', Note::format('====== X ======'));
        $this->assertNull(Note::heading('# not markdown'));
    }
}
