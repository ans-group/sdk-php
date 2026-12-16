<?php

namespace Tests\Domains;

use PHPUnit\Framework\TestCase;
use UKFast\SDK\Domains\WhoisClient;

class WhoisTest extends TestCase
{
    /**
     * @test
     * @dataProvider domainsToSanitise
     */
    public function testSanitisesDomains($unsanitised, $sanitised)
    {
        $this->assertEquals($sanitised, (new WhoisClient())->sanitiseDomain($unsanitised));
    }

    public function domainsToSanitise()
    {
        return [
            [
                'unsanitised' => 'http://foo.example',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'https://foo.example',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'http:/foo.example',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'https:/foo.example',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'foo.example',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'foo.example .baz',
                'sanitised' => 'foo.example%20.baz',
            ],
            [
                'unsanitised' => 'http://foo.example/',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'http://foo.example ',
                'sanitised' => 'foo.example',
            ],
            [
                'unsanitised' => 'http://foo.example/',
                'sanitised' => 'foo.example',
            ],
        ];
    }
}
