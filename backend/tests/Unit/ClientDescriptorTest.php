<?php

namespace Tests\Unit;

use App\Services\Security\ClientDescriptor;
use Illuminate\Http\Request;
use Tests\TestCase;

class ClientDescriptorTest extends TestCase
{
    public function test_windows_chrome_is_described_as_a_desktop_browser(): void
    {
        $descriptor = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
        ));

        $this->assertSame('desktop', $descriptor['device_category']);
        $this->assertSame('windows', $descriptor['os_family']);
        $this->assertSame('10/11', $descriptor['os_version']);
        $this->assertSame('chrome', $descriptor['browser_family']);
        $this->assertSame('120.0.0.0', $descriptor['browser_version']);
        $this->assertSame('web', $descriptor['client_type']);
    }

    public function test_iphone_safari_is_a_smartphone_on_ios(): void
    {
        $descriptor = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1'
        ));

        $this->assertSame('smartphone', $descriptor['device_category']);
        $this->assertSame('ios', $descriptor['os_family']);
        $this->assertSame('17.2', $descriptor['os_version']);
        $this->assertSame('safari', $descriptor['browser_family']);
        $this->assertSame('webkit', $descriptor['browser_engine']);
    }

    public function test_ipad_is_reported_as_a_tablet(): void
    {
        $descriptor = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (iPad; CPU OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1'
        ));

        $this->assertSame('tablet', $descriptor['device_category']);
        $this->assertSame('ipados', $descriptor['os_family']);
    }

    public function test_android_without_mobile_is_a_tablet_and_with_mobile_is_a_phone(): void
    {
        $phone = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'
        ));
        $tablet = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
        ));

        $this->assertSame('smartphone', $phone['device_category']);
        $this->assertSame('android', $phone['os_family']);
        $this->assertSame('tablet', $tablet['device_category']);
    }

    public function test_edge_is_not_reported_as_chrome(): void
    {
        $descriptor = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.2210.91'
        ));

        $this->assertSame('edge', $descriptor['browser_family']);
        $this->assertSame('120.0.2210.91', $descriptor['browser_version']);
    }

    public function test_a_reduced_or_unknown_user_agent_is_reported_as_unknown(): void
    {
        $descriptor = ClientDescriptor::fromRequest($this->request(''));

        $this->assertSame('unknown', $descriptor['device_category']);
        $this->assertSame('unknown', $descriptor['os_family']);
        $this->assertSame('unknown', $descriptor['browser_family']);
        $this->assertNull($descriptor['user_agent']);
    }

    public function test_an_unapproved_client_header_is_still_a_web_browser(): void
    {
        config(['login-security.native_clients' => []]);

        $descriptor = ClientDescriptor::fromRequest($this->request(
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36',
            ['X-Client-Id' => 'unapproved-client', 'X-Client-Version' => '9.9.9'],
        ));

        $this->assertSame('web', $descriptor['client_type']);
        $this->assertNull($descriptor['app_name']);
    }

    public function test_an_approved_client_header_identifies_a_native_application(): void
    {
        config(['login-security.native_clients' => [
            'special-delicacies-android' => [
                'type' => 'android_app',
                'name' => 'Special Delicacies Android',
                'device_category' => 'smartphone',
            ],
        ]]);

        $descriptor = ClientDescriptor::fromRequest($this->request(
            'SpecialDelicacies/1.4.0 (Android 14)',
            ['X-Client-Id' => 'special-delicacies-android', 'X-Client-Version' => '1.4.0'],
        ));

        $this->assertSame('android_app', $descriptor['client_type']);
        $this->assertSame('Special Delicacies Android', $descriptor['app_name']);
        $this->assertSame('1.4.0', $descriptor['app_version']);
        $this->assertSame('smartphone', $descriptor['device_category']);
    }

    private function request(string $userAgent, array $headers = []): Request
    {
        $request = Request::create('/api/v1/customers/login', 'POST');
        $request->headers->set('User-Agent', $userAgent);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
