<?php

namespace App\Tests\Controller;

use App\EventSubscriber\HtmlMinifySubscriber;
use PHPUnit\Framework\TestCase;

/** RM3955: the HTML is sent without useless blanks, the content of pre / textarea / script untouched. */
final class HtmlMinifyTest extends TestCase
{
    public function testBlanksGoButNotWhereTheyMatter(): void
    {
        $html = "<html>\n  <body>\n    <!-- a comment -->\n    <p>\n      <a href=\"/a\">A</a>\n      <a href=\"/b\">B</a>\n    </p>\n    <pre>  keep\n    me  </pre>\n    <textarea>  a\n b</textarea>\n    <script>\n  if (a  <  b) {}\n</script>\n  </body>\n</html>\n";
        $out = HtmlMinifySubscriber::minify($html);
        self::assertStringNotContainsString('a comment', $out);
        self::assertStringContainsString('<p><a href="/a">A</a> <a href="/b">B</a></p>', $out, 'one blank kept between inline elements');
        self::assertStringContainsString("<pre>  keep\n    me  </pre>", $out);
        self::assertStringContainsString("<textarea>  a\n b</textarea>", $out);
        self::assertStringContainsString("<script>\n  if (a  <  b) {}\n</script>", $out);
        self::assertStringStartsWith('<html><body>', $out);
    }
}
