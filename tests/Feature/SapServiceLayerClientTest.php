<?php

namespace Tests\Feature;

use App\Integration\Sap\Exceptions\SapBusinessException;
use App\Integration\Sap\Exceptions\SapSessionUnavailableException;
use App\Integration\Sap\SapCompanyContext;
use App\Integration\Sap\SapServiceLayerClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SapServiceLayerClientTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_client_reuses_server_side_session_and_does_not_expose_credentials(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'top-secret');
        config()->set('sap.session.cache_store', 'array');

        Http::preventStrayRequests();
        Http::fake([
            'https://sap.test/b1s/v2/Login' => Http::response(['SessionId' => 'session-123'], 200, ['Set-Cookie' => 'ROUTEID=.node1; Path=/']),
            'https://sap.test/b1s/v2/PurchaseOrders(42)' => Http::response(['DocEntry' => 42, 'DocNum' => 26000812]),
        ]);

        $client = $this->app->make(SapServiceLayerClient::class);
        $first = $client->request('GET', '/PurchaseOrders(42)')->json();
        $second = $client->request('GET', '/PurchaseOrders(42)')->json();

        $this->assertSame(42, $first['DocEntry']);
        $this->assertSame(26000812, $second['DocNum']);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->url() === 'https://sap.test/b1s/v2/Login'
            && $request['Password'] === 'top-secret');
        Http::assertSent(fn ($request) => $request->url() === 'https://sap.test/b1s/v2/PurchaseOrders(42)'
            && str_contains($request->header('Cookie')[0] ?? '', 'B1SESSION=session-123'));
        $this->assertDatabaseMissing('sap_api_logs', ['error_message' => 'top-secret']);
    }

    public function test_client_keeps_separate_service_layer_sessions_for_each_company_database(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'top-secret');
        config()->set('sap.session.cache_store', 'array');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://sap.test/b1s/v2/Login') {
                return Http::response([
                    'SessionId' => 'session-'.$request['CompanyDB'],
                ]);
            }

            return Http::response(['DocEntry' => 42]);
        });

        $companies = $this->app->make(SapCompanyContext::class);
        $client = $this->app->make(SapServiceLayerClient::class);

        $client->request('GET', '/PurchaseOrders(42)');
        $companies->select('SECOND_DB');
        $client->request('GET', '/PurchaseOrders(42)');

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/Login'
            && $request['CompanyDB'] === 'TEST_DB');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/Login'
            && $request['CompanyDB'] === 'SECOND_DB');
        $this->assertDatabaseHas('sap_api_logs', ['company_db' => 'TEST_DB', 'result' => 'SUCCESS']);
        $this->assertDatabaseHas('sap_api_logs', ['company_db' => 'SECOND_DB', 'result' => 'SUCCESS']);
    }

    public function test_client_uses_company_specific_credentials_when_configured(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.username', 'global-user');
        config()->set('sap.password', 'global-password');
        config()->set('sap.company_credentials.SECOND_DB', [
            'username' => 'ial-user',
            'password' => 'ial-password',
        ]);
        config()->set('sap.session.cache_store', 'array');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://sap.test/b1s/v2/Login') {
                return Http::response(['SessionId' => 'session-'.$request['CompanyDB']]);
            }

            return Http::response(['DocEntry' => 42]);
        });

        $companies = $this->app->make(SapCompanyContext::class);
        $companies->select('SECOND_DB');
        $this->app->make(SapServiceLayerClient::class)->request('GET', '/PurchaseOrders(42)');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/Login'
            && $request['CompanyDB'] === 'SECOND_DB'
            && $request['UserName'] === 'ial-user'
            && $request['Password'] === 'ial-password');
    }

    public function test_client_logs_the_original_sap_error_for_administrative_diagnosis(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'top-secret');
        config()->set('sap.session.cache_store', 'array');

        Http::preventStrayRequests();
        Http::fake([
            'https://sap.test/b1s/v2/Login' => Http::response(['SessionId' => 'session-123']),
            'https://sap.test/b1s/v2/PurchaseRequests' => Http::response([
                'error' => [
                    'code' => '-10',
                    'message' => ['value' => 'Invalid property U_U_WebTxnId'],
                ],
            ], 400),
        ]);

        try {
            $this->app->make(SapServiceLayerClient::class)->request('POST', '/PurchaseRequests', ['json' => []]);
            $this->fail('The SAP business exception was not thrown.');
        } catch (SapBusinessException $exception) {
            $this->assertSame('Invalid property U_U_WebTxnId', $exception->technicalMessage);
        }

        $this->assertDatabaseHas('sap_api_logs', [
            'company_db' => 'TEST_DB',
            'result' => 'ERROR',
            'error_code' => '-10',
            'error_message' => 'Invalid property U_U_WebTxnId',
        ]);
    }

    public function test_company_connection_error_clears_the_cached_session_without_repeating_the_post(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'top-secret');
        config()->set('sap.session.cache_store', 'array');

        Http::preventStrayRequests();
        Http::fake([
            'https://sap.test/b1s/v2/Login' => Http::sequence()
                ->push(['SessionId' => 'session-old'])
                ->push(['SessionId' => 'session-new']),
            'https://sap.test/b1s/v2/Logout' => Http::response(null, 204),
            'https://sap.test/b1s/v2/PurchaseRequests' => Http::sequence()
                ->push(['error' => ['code' => -103, 'message' => ['value' => 'Unable to connect to company']]], 400)
                ->push(['DocEntry' => 532], 201),
        ]);

        $client = $this->app->make(SapServiceLayerClient::class);

        try {
            $client->request('POST', '/PurchaseRequests', ['json' => []]);
            $this->fail('SAP company connection error must be returned to the caller.');
        } catch (SapBusinessException $exception) {
            $this->assertTrue($exception->isCompanyConnectionFailure());
            $this->assertStringContainsString('CompanyDB', $exception->getMessage());
        }

        // Login, the refused POST, and the logout of the dropped session; the POST itself is never repeated.
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/Logout'
            && str_contains($request->header('Cookie')[0] ?? '', 'B1SESSION=session-old'));
        $this->assertSame(532, $client->request('POST', '/PurchaseRequests', ['json' => []])->json('DocEntry'));
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/PurchaseRequests'
            && str_contains($request->header('Cookie')[0] ?? '', 'B1SESSION=session-new'));
    }

    public function test_a_failed_login_holds_back_further_logins_with_a_growing_delay(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'top-secret');
        config()->set('sap.session.cache_store', 'array');
        config()->set('sap.session.login_backoff_seconds', 60);
        config()->set('sap.session.login_backoff_max_seconds', 600);

        Http::preventStrayRequests();
        Http::fake([
            'https://sap.test/b1s/v2/Login' => Http::sequence()
                ->push(['error' => ['code' => 100000027, 'message' => ['value' => 'Fail to get DB Credentials from SLD']]], 500)
                ->push(['error' => ['code' => 100000027, 'message' => ['value' => 'Fail to get DB Credentials from SLD']]], 500)
                ->push(['SessionId' => 'session-123']),
            'https://sap.test/b1s/v2/PurchaseOrders(42)' => Http::response(['DocEntry' => 42]),
        ]);

        $client = $this->app->make(SapServiceLayerClient::class);
        $attempt = function () use ($client): ?string {
            try {
                $client->request('GET', '/PurchaseOrders(42)');

                return null;
            } catch (SapSessionUnavailableException $exception) {
                return $exception->getMessage();
            }
        };

        $this->assertStringContainsString('Fail to get DB Credentials from SLD', (string) $attempt());
        $this->assertStringContainsString('ditahan', (string) $attempt());
        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->assertNotNull($attempt());
        Http::assertSentCount(2);

        // The second consecutive failure doubles the delay to 120 seconds.
        $this->travel(61)->seconds();
        $this->assertStringContainsString('2 kali gagal', (string) $attempt());
        Http::assertSentCount(2);

        $this->travel(60)->seconds();
        $this->assertNull($attempt());
        Http::assertSentCount(4);
        $this->assertDatabaseHas('sap_api_logs', ['endpoint' => '/PurchaseOrders(42)', 'result' => 'ERROR']);
        $this->assertDatabaseMissing('sap_api_logs', ['error_message' => 'top-secret']);
    }

    public function test_a_session_is_reused_until_its_maximum_age_and_the_replaced_session_is_logged_out(): void
    {
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'top-secret');
        config()->set('sap.session.cache_store', 'array');
        config()->set('sap.session.ttl_seconds', 3600);

        Http::preventStrayRequests();
        Http::fake([
            'https://sap.test/b1s/v2/Login' => Http::sequence()
                ->push(['SessionId' => 'session-old'], 200, ['Set-Cookie' => 'ROUTEID=.node1; Path=/'])
                ->push(['SessionId' => 'session-new']),
            'https://sap.test/b1s/v2/Logout' => Http::response(null, 204),
            'https://sap.test/b1s/v2/PurchaseOrders(42)' => Http::response(['DocEntry' => 42]),
        ]);

        $client = $this->app->make(SapServiceLayerClient::class);
        $client->request('GET', '/PurchaseOrders(42)');
        $this->travel(59)->minutes();
        $client->request('GET', '/PurchaseOrders(42)');
        Http::assertSentCount(3);

        $this->travel(2)->minutes();
        $client->request('GET', '/PurchaseOrders(42)');

        Http::assertSentCount(6);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/Logout'
            && $request->header('Cookie')[0] === 'B1SESSION=session-old; ROUTEID=.node1');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sap.test/b1s/v2/PurchaseOrders(42)'
            && str_contains($request->header('Cookie')[0] ?? '', 'B1SESSION=session-new'));
    }
}
