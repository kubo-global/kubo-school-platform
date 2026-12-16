<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use KuboKolibri\Client\KolibriClient;
use KuboKolibri\Services\KolibriProvisioner;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Regression tests for the Kolibri bridge security fixes (fix/kolibri-bridge-security).
 * The bridge is a KUBO module, so it's tested here against the real models, roles and
 * factories rather than in isolation. On the offline school LAN pupils hold valid
 * low-privilege accounts, so "a pupil cannot…" is the security-critical assertion.
 */
class KolibriBridgeSecurityTest extends TestCase
{
    use RefreshDatabase;

    // --- The Kolibri catalogue is staff-only ---

    #[Test]
    public function a_pupil_cannot_browse_the_kolibri_catalogue(): void
    {
        // Guarded before the controller ever resolves the (network-bound) client.
        $this->actingAs($this->student)
            ->getJson(route('kolibri.channels'))
            ->assertForbidden();
    }

    // --- Learner passwords fail closed without a secret (the account-takeover fix) ---

    #[Test]
    public function provisioning_refuses_a_guessable_password_when_the_secret_is_unset(): void
    {
        $provisioner = $this->provisionerWithSecret('');

        $this->expectException(\RuntimeException::class);
        $provisioner->kolibriPassword($this->student);
    }

    #[Test]
    public function a_configured_secret_yields_a_deterministic_16_char_password(): void
    {
        $provisioner = $this->provisionerWithSecret('a-strong-random-value');

        $first = $provisioner->kolibriPassword($this->student);
        $again = $provisioner->kolibriPassword($this->student);

        $this->assertSame(16, strlen($first));
        $this->assertSame($first, $again);
    }

    /** Build a provisioner without the network-bound KolibriClient constructor. */
    private function provisionerWithSecret(string $secret): KolibriProvisioner
    {
        $ref = new \ReflectionClass(KolibriProvisioner::class);
        $provisioner = $ref->newInstanceWithoutConstructor();
        $prop = $ref->getProperty('passwordSecret');
        $prop->setAccessible(true);
        $prop->setValue($provisioner, $secret);

        return $provisioner;
    }

    // --- Exercise cloning is not silently broken (the private-method fix) ---

    #[Test]
    public function the_kolibri_client_get_method_is_public_so_cloning_can_read_questions(): void
    {
        // PerseusReader::readQuestions() calls $client->get() from another class;
        // if it regresses to private, every clone-exercise silently returns [].
        $this->assertTrue(
            (new \ReflectionMethod(KolibriClient::class, 'get'))->isPublic()
        );
    }
}
