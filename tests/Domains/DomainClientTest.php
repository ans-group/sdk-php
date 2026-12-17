<?php

namespace Tests\Domains;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use UKFast\SDK\Domains\DomainClient;
use UKFast\SDK\Domains\Entities\Domain;
use UKFast\SDK\Domains\Entities\DomainPrivacyQuote;
use UKFast\SDK\Domains\Entities\DomainRegistrant;
use UKFast\SDK\Domains\Entities\DomainRegistrantAddress;
use UKFast\SDK\Domains\Entities\DomainRegistrantCompany;
use UKFast\SDK\Domains\Entities\DomainRegistrantContact;
use UKFast\SDK\Domains\Entities\Nameserver;
use UKFast\SDK\Exception\InvalidJsonException;
use UKFast\SDK\Exception\NotFoundException;

class DomainClientTest extends TestCase
{
    /**
     * @var array
     */
    private $history = [];

    /**
     * @param Response[] $responses
     * @return DomainClient
     */
    private function client($responses)
    {
        $this->history = [];
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));

        return new DomainClient(new Guzzle(['handler' => $handler]));
    }

    /**
     * @return \Psr\Http\Message\RequestInterface
     */
    private function lastRequest()
    {
        return end($this->history)['request'];
    }

    private function domainData()
    {
        return [
            'name' => 'example.test',
            'registrar' => ['name' => 'Tucows'],
            'client' => ['id' => 1234, 'name' => 'Example Client'],
            'registration' => ['date' => '2022-11-25', 'status' => 'Registered until expiry date'],
            'renewal' => ['date' => '2027-11-25', 'auto' => true],
            'transfer' => ['locked' => false],
            'expiry' => ['date' => '2027-11-25'],
            'registrant' => ['privacy' => true],
            'created_at' => '2022-11-25T12:00:00+00:00',
            'updated_at' => '2026-09-26T19:39:39+01:00',
        ];
    }

    public function testGetByNameReadsTheV2DomainIntoTheExistingProperties()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => $this->domainData(), 'meta' => []])),
        ]);

        $domain = $client->getByName('example.test');

        $this->assertEquals('GET', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test', (string) $this->lastRequest()->getUri());
        $this->assertInstanceOf(Domain::class, $domain);

        // The properties a v1 domain had, with the same values v1 gives.
        $this->assertEquals('example.test', $domain->name);
        $this->assertEquals('Registered until expiry date', $domain->status);
        $this->assertEquals(1234, $domain->clientId);
        $this->assertEquals('Tucows', $domain->registrar);
        $this->assertEquals('2022-11-25', $domain->registeredAt);
        $this->assertEquals('2027-11-25', $domain->renewalAt);
        $this->assertTrue($domain->autoRenew);
        $this->assertTrue($domain->whoisPrivacy);

        // v2's record timestamp: v1 gave a date that stayed at the
        // registration date, even after a renewal.
        $this->assertEquals('2026-09-26T19:39:39+01:00', $domain->updatedAt);

        // Only in v2.
        $this->assertEquals('Example Client', $domain->clientName);
        $this->assertEquals('2027-11-25', $domain->expiresAt);
        $this->assertFalse($domain->transferLocked);
        $this->assertEquals('2022-11-25T12:00:00+00:00', $domain->createdAt);
    }

    public function testGetPageListsV2Domains()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => [$this->domainData()],
                'meta' => ['pagination' => ['total' => 1, 'count' => 1, 'per_page' => 49, 'total_pages' => 1]],
            ])),
        ]);

        $page = $client->getPage(1, 49);

        $this->assertStringStartsWith('v2/domains?', (string) $this->lastRequest()->getUri());
        $this->assertNotFalse(strpos((string) $this->lastRequest()->getUri(), 'per_page=49'));
        $this->assertInstanceOf(Domain::class, $page->getItems()[0]);
        $this->assertEquals('2027-11-25', $page->getItems()[0]->renewalAt);
    }

    public function testGetRegistrationStatusesReturnsTheAccountStatusNames()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => [
                    ['name' => 'Registered until expiry date'],
                    ['name' => 'Pending transfer'],
                ],
            ])),
        ]);

        $this->assertSame(
            ['Registered until expiry date', 'Pending transfer'],
            $client->getRegistrationStatuses()
        );
        $this->assertSame('GET', $this->lastRequest()->getMethod());
        $this->assertSame('v2/domain-statuses', (string) $this->lastRequest()->getUri());
    }

    public function testGetRegistrationStatusesAllowsAnEmptyCollection()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => []])),
        ]);

        $this->assertSame([], $client->getRegistrationStatuses());
    }

    public function testGetRegistrationStatusesRejectsMalformedItems()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => [['name' => '']]])),
        ]);

        $this->expectException(InvalidJsonException::class);
        $client->getRegistrationStatuses();
    }

    public function testGetRegistrationStatusesUsesTheStandardNotFoundException()
    {
        $client = $this->client([
            new Response(404, [], json_encode(['errors' => []])),
        ]);

        $this->expectException(NotFoundException::class);
        $client->getRegistrationStatuses();
    }

    public function testUpdateSendsOnlyAutoRenew()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $domain = new Domain();
        $domain->name = 'example.test';
        $domain->autoRenew = false;
        $domain->whoisPrivacy = false;

        $this->assertTrue($client->update($domain));
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test', (string) $this->lastRequest()->getUri());
        $this->assertEquals(
            ['renewal' => ['auto' => false]],
            json_decode((string) $this->lastRequest()->getBody(), true)
        );
    }

    public function testUpdateSendsTheClientWhenSet()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $domain = new Domain();
        $domain->name = 'example.test';
        $domain->clientId = 1234;

        $this->assertTrue($client->update($domain));
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals(
            ['client' => ['id' => 1234]],
            json_decode((string) $this->lastRequest()->getBody(), true)
        );
    }

    public function testUpdateClearsAnExistingClientWhenSetToNull()
    {
        $client = $this->client([new Response(200)]);
        $domain = new Domain(json_decode(json_encode($this->domainData())));
        $domain->clientId = null;
        $domain->autoRenew = null;

        $this->assertTrue($client->update($domain));
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test', (string) $this->lastRequest()->getUri());
        $this->assertSame(
            ['client' => ['id' => null]],
            json_decode((string) $this->lastRequest()->getBody(), true)
        );
    }

    public function testUpdateOmitsAnUnchangedClientOnAFetchedDomain()
    {
        $client = $this->client([new Response(200)]);
        $domain = new Domain(json_decode(json_encode($this->domainData())));
        $domain->autoRenew = false;

        $this->assertTrue($client->update($domain));
        $this->assertSame(
            ['renewal' => ['auto' => false]],
            json_decode((string) $this->lastRequest()->getBody(), true)
        );
    }

    public function testUpdateCanExplicitlyClearClientOnANewDomain()
    {
        $client = $this->client([new Response(200)]);
        $domain = new Domain();
        $domain->name = 'example.test';
        $domain->clientId = null;

        $this->assertTrue($client->update($domain));
        $this->assertSame(
            ['client' => ['id' => null]],
            json_decode((string) $this->lastRequest()->getBody(), true)
        );
    }

    public function testUpdateTracksClientChangesAfterASuccessfulUpdate()
    {
        $client = $this->client([new Response(200), new Response(200)]);
        $domain = new Domain((object) ['name' => 'example.test', 'client' => (object) ['id' => null]]);
        $domain->clientId = 1234;
        $this->assertTrue($client->update($domain));
        $this->assertSame(['client' => ['id' => 1234]], json_decode((string) $this->lastRequest()->getBody(), true));

        $domain->clientId = null;
        $this->assertTrue($client->update($domain));
        $this->assertSame(['client' => ['id' => null]], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testFailedUpdateKeepsTheClientChangeDirty()
    {
        $client = $this->client([new Response(422, [], '{}'), new Response(200)]);
        $domain = new Domain();
        $domain->name = 'example.test';
        $domain->clientId = null;

        try {
            $client->update($domain);
            $this->fail('The failed update should throw an exception.');
        } catch (\UKFast\SDK\Exception\ValidationException $exception) {
            $this->assertSame(422, $exception->getResponse()->getStatusCode());
        }

        $this->assertTrue($client->update($domain));
        $this->assertSame(['client' => ['id' => null]], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testUpdateOmitsClientWhenChangedBackToItsOriginalValue()
    {
        $client = $this->client([new Response(200)]);
        $domain = new Domain(json_decode(json_encode($this->domainData())));
        $domain->clientId = null;
        $domain->clientId = 1234;
        $domain->autoRenew = false;

        $this->assertTrue($client->update($domain));
        $this->assertSame(
            ['renewal' => ['auto' => false]],
            json_decode((string) $this->lastRequest()->getBody(), true)
        );
    }

    public function testCopiedDomainRetainsItsPropertiesAndClientChanges()
    {
        $domain = new Domain(json_decode(json_encode($this->domainData())));
        $domain->clientId = null;
        $copy = $domain->copy();

        $this->assertSame('example.test', $copy->name);
        $this->assertSame(['clientId' => null], $copy->getDirty());
        $this->assertNull($copy->clientId);
    }

    public function testDomainJsonIncludesClientIdAndPublicProperties()
    {
        $domain = new Domain(json_decode(json_encode($this->domainData())));
        $serialized = json_decode(json_encode($domain), true);

        $this->assertSame(1234, $serialized['clientId']);
        $this->assertSame('example.test', $serialized['name']);
        $this->assertArrayNotHasKey('attributes', $serialized);

        $domain->clientId = null;
        $serialized = json_decode(json_encode($domain), true);
        $this->assertArrayHasKey('clientId', $serialized);
        $this->assertNull($serialized['clientId']);
    }

    public function testDeleteByNameDeletesTheV2Domain()
    {
        $client = $this->client([new Response(204)]);

        $this->assertTrue($client->deleteByName('example.test'));
        $this->assertEquals('DELETE', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test', (string) $this->lastRequest()->getUri());
    }

    public function testGetNameserversByNameReadsV2Nameservers()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => [
                    ['host' => 'ns1.example.net', 'ip' => null],
                    ['host' => 'ns2.example.net', 'ip' => null],
                ],
                'meta' => [],
            ])),
        ]);

        $nameservers = $client->getNameserversByName('example.test');

        $this->assertEquals('v2/domains/example.test/nameservers', (string) $this->lastRequest()->getUri());
        $this->assertCount(2, $nameservers);
        $this->assertInstanceOf(Nameserver::class, $nameservers[0]);
        $this->assertEquals('ns1.example.net', $nameservers[0]->host);
        $this->assertNull($nameservers[0]->ip);
    }

    public function testUpdateNameserversReplacesTheWholeList()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $this->assertTrue($client->updateNameservers('example.test', [
            new Nameserver((object) ['host' => 'ns1.example.test', 'ip' => '203.0.113.10']),
            new Nameserver((object) ['host' => 'ns2.example.net']),
        ]));

        $this->assertEquals('PUT', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test/nameservers', (string) $this->lastRequest()->getUri());
        $this->assertEquals([
            ['host' => 'ns1.example.test', 'ip' => '203.0.113.10'],
            ['host' => 'ns2.example.net', 'ip' => null],
        ], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testGetRegistrantByNameReadsTheRegistrant()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => [
                    'name' => 'Example Ltd',
                    'type' => 'LTD',
                    'company' => ['number' => '01234567', 'trading_as' => 'Example'],
                    'contact' => ['name' => 'Jane Smith', 'email' => 'jane@example.test', 'phone' => '+44.1234567890'],
                    'address' => [
                        'line1' => '1 High Street',
                        'line2' => null,
                        'city' => 'Stockport',
                        'county' => 'Greater Manchester',
                        'postcode' => 'SK1 1AA',
                        'country' => 'GB',
                    ],
                ],
                'meta' => [],
            ])),
        ]);

        $registrant = $client->getRegistrantByName('example.test');

        $this->assertEquals('v2/domains/example.test/registrant', (string) $this->lastRequest()->getUri());
        $this->assertInstanceOf(DomainRegistrant::class, $registrant);
        $this->assertEquals('Example Ltd', $registrant->name);
        $this->assertEquals('LTD', $registrant->type);
        $this->assertEquals('01234567', $registrant->company->number);
        $this->assertEquals('Example', $registrant->company->tradingAs);
        $this->assertEquals('jane@example.test', $registrant->contact->email);
        $this->assertEquals('SK1 1AA', $registrant->address->postcode);
        $this->assertNull($registrant->address->line2);
    }

    public function testUpdateRegistrantOmitsAnUnchangedName()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $registrant = new DomainRegistrant([
            'name' => 'Example Ltd',
            'type' => 'LTD',
            'company' => new DomainRegistrantCompany(['number' => '01234567', 'tradingAs' => null]),
            'contact' => new DomainRegistrantContact([
                'name' => 'Jane Smith',
                'email' => 'jane@example.test',
                'phone' => '+44.1234567890',
            ]),
            'address' => new DomainRegistrantAddress([
                'line1' => '1 High Street',
                'city' => 'Stockport',
                'county' => 'Greater Manchester',
                'postcode' => 'SK1 1AA',
                'country' => 'GB',
            ]),
        ]);

        $this->assertTrue($client->updateRegistrant('example.test', $registrant));
        $this->assertEquals('PUT', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test/registrant', (string) $this->lastRequest()->getUri());
        $this->assertSame([
            'type' => 'LTD',
            'company' => ['number' => '01234567', 'trading_as' => null],
            'contact' => ['name' => 'Jane Smith', 'email' => 'jane@example.test', 'phone' => '+44.1234567890'],
            'address' => [
                'line1' => '1 High Street',
                'line2' => null,
                'city' => 'Stockport',
                'county' => 'Greater Manchester',
                'postcode' => 'SK1 1AA',
                'country' => 'GB',
            ],
        ], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testUpdateRegistrantLeavesOutAMissingContactOrAddress()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $client->updateRegistrant('example.test', new DomainRegistrant(['type' => 'IND']));

        $this->assertSame([
            'type' => 'IND',
            'company' => ['number' => null, 'trading_as' => null],
        ], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testUpdateRegistrantSendsAChangedRegistrantName()
    {
        $client = $this->client([new Response(200)]);
        $registrant = new DomainRegistrant([
            'name' => 'Old Example Ltd',
            'contact' => new DomainRegistrantContact(['name' => 'Jane Smith']),
        ]);
        $registrant->name = 'Example Ltd';

        $this->assertTrue($client->updateRegistrant('example.com', $registrant));

        $body = json_decode((string) $this->lastRequest()->getBody(), true);
        $this->assertSame('Example Ltd', $body['name']);
        $this->assertSame('Jane Smith', $body['contact']['name']);
    }

    public function testUpdateRegistrantCanExplicitlySendANullName()
    {
        $client = $this->client([new Response(200)]);

        $registrant = new DomainRegistrant(['name' => 'Example Ltd']);
        $registrant->name = null;
        $client->updateRegistrant('example.com', $registrant);

        $body = json_decode((string) $this->lastRequest()->getBody(), true);
        $this->assertArrayHasKey('name', $body);
        $this->assertNull($body['name']);
    }

    public function testUpdateWhoisPrivacySendsOnlyThePrivacySetting()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $this->assertTrue($client->updateWhoisPrivacy('example.test', true));
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test', (string) $this->lastRequest()->getUri());
        $this->assertSame(
            '{"registrant":{"privacy":true}}',
            (string) $this->lastRequest()->getBody()
        );

        $this->assertTrue($client->updateWhoisPrivacy('example.test', false));
        $this->assertSame(
            '{"registrant":{"privacy":false}}',
            (string) $this->lastRequest()->getBody()
        );
    }

    public function testUpdateWhoisPrivacySendsTheQuotedPriceWhenGiven()
    {
        $client = $this->client([
            new Response(200, [], json_encode(['data' => ['id' => 'example.test'], 'meta' => []])),
        ]);

        $this->assertTrue($client->updateWhoisPrivacy('example.test', true, '6.50'));
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test', (string) $this->lastRequest()->getUri());
        $this->assertSame(
            '{"registrant":{"privacy":true,"privacy_price":"6.50"}}',
            (string) $this->lastRequest()->getBody()
        );
    }

    public function testGetPrivacyQuoteReturnsTheChargeablePrice()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => ['available' => true, 'price' => '6.50', 'period' => 2, 'paid_until' => null],
                'meta' => [],
            ])),
        ]);

        $quote = $client->getPrivacyQuote('example.test');

        $this->assertEquals('GET', $this->lastRequest()->getMethod());
        $this->assertEquals('v2/domains/example.test/privacy', (string) $this->lastRequest()->getUri());
        $this->assertInstanceOf(DomainPrivacyQuote::class, $quote);
        $this->assertTrue($quote->available);
        $this->assertSame('6.50', $quote->price);
        $this->assertSame(2, $quote->period);
        $this->assertNull($quote->paidUntil);
    }

    public function testGetPrivacyQuoteReturnsAFreePrice()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => ['available' => true, 'price' => '0.00', 'period' => 1, 'paid_until' => null],
                'meta' => [],
            ])),
        ]);

        $quote = $client->getPrivacyQuote('example.test');

        $this->assertTrue($quote->available);
        $this->assertSame('0.00', $quote->price);
        $this->assertNull($quote->paidUntil);
    }

    public function testGetPrivacyQuoteReturnsWhenPrivacyIsAlreadyPaidUntil()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => ['available' => true, 'price' => '0.00', 'period' => 1, 'paid_until' => '2027-03-01'],
                'meta' => [],
            ])),
        ]);

        $quote = $client->getPrivacyQuote('example.test');

        $this->assertSame('0.00', $quote->price);
        $this->assertInstanceOf(\DateTime::class, $quote->paidUntil);
        $this->assertSame('2027-03-01', $quote->paidUntil->format('Y-m-d'));
    }

    public function testGetPrivacyQuoteReturnsANullPriceWhenPrivacyIsUnavailable()
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'data' => ['available' => false, 'price' => null, 'period' => 1, 'paid_until' => null],
                'meta' => [],
            ])),
        ]);

        $quote = $client->getPrivacyQuote('example.test');

        $this->assertFalse($quote->available);
        $this->assertNull($quote->price);
        $this->assertNull($quote->paidUntil);
    }

    public function testUpdateWithNothingSetSendsNoRequest()
    {
        $client = $this->client([]);

        $domain = new Domain();
        $domain->name = 'example.test';

        $this->assertTrue($client->update($domain));
        $this->assertCount(0, $this->history);
    }
}
