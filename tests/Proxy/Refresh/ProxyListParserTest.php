<?php

declare(strict_types=1);

namespace App\Tests\Proxy\Refresh;

use App\Proxy\Refresh\ProxyListParser;
use PHPUnit\Framework\TestCase;

final class ProxyListParserTest extends TestCase
{
    public function testParsesValidEntriesAndSortsUnique(): void
    {
        $parser = new ProxyListParser();

        $entries = $parser->parse("203.0.113.10:8080\n198.51.100.1:80\n203.0.113.10:8080");

        $this->assertSame(['198.51.100.1:80', '203.0.113.10:8080'], $entries);
    }

    public function testRejectsInvalidPorts(): void
    {
        $parser = new ProxyListParser();

        $entries = $parser->parse(implode("\n", [
            '203.0.113.1:0',
            '203.0.113.2:65536',
            '203.0.113.3:99999',
            '203.0.113.4:65535',
            '203.0.113.5:80',
        ]));

        $this->assertSame(['203.0.113.4:65535', '203.0.113.5:80'], $entries);
    }

    public function testRejectsInvalidIpv4Addresses(): void
    {
        $parser = new ProxyListParser();

        $entries = $parser->parse(implode("\n", [
            '256.1.1.1:80',
            '01.2.3.4:80',
            '1.2.3:80',
            '999.1.1.1:80',
            '192.168.1.1:3128',
        ]));

        $this->assertSame(['192.168.1.1:3128'], $entries);
    }

    public function testDeduplicatesAndHandlesWhitespace(): void
    {
        $parser = new ProxyListParser();

        $text = "  203.0.113.10:8080\t\n 198.51.100.1:80  203.0.113.10:08080 \r\n198.51.100.1:80\n";
        $entries = $parser->parse($text);

        $this->assertSame(['198.51.100.1:80', '203.0.113.10:8080'], $entries);
    }
}
