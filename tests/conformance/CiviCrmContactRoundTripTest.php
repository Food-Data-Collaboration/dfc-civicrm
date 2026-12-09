<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Api4\Contact;
use Civi\Dfc\V2\Mapping\CiviCrmContactPersistence;
use Civi\Dfc\V2\Mapping\ContactMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Real CiviCRM conformance test; run separately from no-CMS unit tests. */
#[Group('civicrm')]
#[CoversClass(CiviCrmContactPersistence::class)]
final class CiviCrmContactRoundTripTest extends TestCase
{
    public function testOrganizationContactAddressPhoneEmailWebsiteDfcRoundTripIsNormalisedAndCleanedUp(): void
    {
        if (!class_exists(\Civi::class) || !class_exists(Contact::class)) {
            self::markTestSkipped('CiviCRM is not booted; run inside a supported CiviCRM conformance environment.');
        }

        $token = bin2hex(random_bytes(6));
        $source = [
            '@type' => 'dfc-b:Enterprise', // DFC alias for Organization
            'dfc-b:name' => 'DFC Round Trip Disposable Farm ' . $token,
            'dfc-b:websitePage' => 'https://roundtrip-' . $token . '.example.test',
            'dfc-b:email' => 'roundtrip-' . $token . '@example.test',
            'dfc-b:hasPhoneNumber' => [
                ['@type' => 'dfc-b:PhoneNumber', 'dfc-b:phoneNumber' => '01234567890'],
            ],
            'dfc-b:hasAddress' => [
                '@type' => 'dfc-b:Address',
                'dfc-b:street' => '1 Farm Road',
                'dfc-b:city' => 'Leeds',
                'dfc-b:postcode' => 'LS1 1AA',
            ],
        ];

        $before = count((array) Contact::get(FALSE)->execute());
        $contactId = null;
        $mapper = new ContactMapper();
        $persistence = new CiviCrmContactPersistence();

        try {
            $sourceMapped = $mapper->import($source);
            $contactId = $persistence->create($sourceMapped, FALSE);

            $exported = $persistence->exportContact($contactId, FALSE);
            $reimported = $mapper->import($exported); // DFC JSON-LD -> ContactMapper output again

            self::assertSame($this->selected($source), $this->selected($exported));
            self::assertSame($this->selected($exported), $this->selected(
                $mapper->exportContact(
                    $reimported['contact'],
                    $reimported['address'],
                    $reimported['phones'],
                    $reimported['emails'],
                    $this->exportWebsiteList($exported)
                )
            ));

            // Re-import is stable: applying the exporter to re-imported data
            // produces the same DFC canonical form.
            $reexportedFromReimport = $mapper->exportContact(
                $reimported['contact'],
                $reimported['address'],
                $reimported['phones'],
                $reimported['emails'],
                $this->exportWebsiteList($exported)
            );
            self::assertSame($this->selected($exported), $this->selected($reexportedFromReimport));
        } finally {
            if ($contactId !== null) {
                Contact::delete(FALSE)
                    ->addWhere('id', '=', $contactId)
                    ->setUseTrash(FALSE)
                    ->execute();
            }
            $after = count((array) Contact::get(FALSE)->execute());
            self::assertSame($before, $after, 'Disposable contact cleanup must restore contact invariant.');
        }
    }

    public function testRegionIsNeitherDiscardedNorConflatedAndRoundTripsOnlyWithExplicitVerifiedTarget(): void
    {
        if (!class_exists(\Civi::class) || !class_exists(Contact::class)) {
            self::markTestSkipped('CiviCRM is not booted.');
        }

        $before = count((array) Contact::get(FALSE)->execute());
        $contactId = null;
        $source = [
            '@type' => 'dfc-b:Organization',
            'dfc-b:name' => 'DFC Region Round Trip ' . bin2hex(random_bytes(4)),
            'dfc-b:hasAddress' => ['@type' => 'dfc-b:Address', 'dfc-b:region' => 'Cymru'],
        ];
        $persistence = new CiviCrmContactPersistence();
        $mapped = (new ContactMapper())->import($source);

        try {
            try {
                $persistence->create($mapped, FALSE); // no explicit region target
                self::fail('Supplied region must not be silently discarded.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('no verified LWA Region target', $e->getMessage());
            }

            $contactId = $persistence->create($mapped, FALSE, 'Organisation_Data.Region');
            $exported = $persistence->exportContact($contactId, FALSE, 'Organisation_Data.Region');
            $address = $exported['dfc-b:hasAddress'] ?? [];
            self::assertIsArray($address);
            self::assertSame('Cymru', $address['dfc-b:region'] ?? null);
            self::assertArrayNotHasKey('dfc-b:city', $address); // no invented County/city
        } finally {
            if ($contactId !== null) {
                Contact::delete(FALSE)->addWhere('id', '=', $contactId)->setUseTrash(FALSE)->execute();
            }
            self::assertSame($before, count((array) Contact::get(FALSE)->execute()));
        }
    }

    /** @return array<string,mixed> */
    private function selected(array $dfc): array
    {
        $mapped = (new ContactMapper())->import($dfc);
        $website = $dfc['dfc-b:websitePage'] ?? '';
        if (is_array($website)) {
            $website = $website[0] ?? '';
        }

        $phone = '';
        $phones = $dfc['dfc-b:hasPhoneNumber'] ?? [];
        if (isset($phones[0]['dfc-b:phoneNumber'])) {
            $phone = $phones[0]['dfc-b:phoneNumber'];
        } elseif (isset($phones['dfc-b:phoneNumber'])) {
            $phone = $phones['dfc-b:phoneNumber'];
        }

        $address = $mapped['address'] ?? [];
        return [
            'name' => $dfc['dfc-b:name'] ?? '',
            'email' => $dfc['dfc-b:email'] ?? '',
            'website' => $website,
            'phone' => $phone,
            'street' => $address['street_address'] ?? '',
            'city' => $address['city'] ?? '',
            'postcode' => $address['postal_code'] ?? '',
        ];
    }

    /** @return list<array{url:string}> */
    private function exportWebsiteList(array $exported): array
    {
        $websites = $exported['dfc-b:websitePage'] ?? [];
        if (is_string($websites)) {
            $websites = [$websites];
        }
        $result = [];
        foreach ($websites as $website) {
            if (is_scalar($website) && (string) $website !== '') {
                $result[] = ['url' => (string) $website];
            }
        }
        return $result;
    }
}
