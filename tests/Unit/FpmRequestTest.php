<?php

namespace Laravel\Vapor\Tests\Unit;

use Carbon\Carbon;
use Laravel\Vapor\Runtime\Fpm\FpmRequest;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FpmRequestTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2021-01-01 00:00:00');
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function test_query_string_is_decoded_for_elb_requests()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'multiValueQueryStringParameters' => [
                'Host' => [$host = '2000-01-01%2000%3A00%3A00'],
            ],
            'requestContext' => [
                'elb' => true,
            ],
        ]);

        $this->assertSame(http_build_query(['Host' => urldecode($host)]), $request->serverVariables['QUERY_STRING']);
    }

    public function test_api_gateway_headers_are_handled()
    {
        $trace = ['Root=1-7696740c-c075312a25f21abe1ca19805;foobar'];
        $for = ['172.105.167.153', '70.132.20.166'];
        $port = ['443'];
        $proto = ['https'];

        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'multiValueHeaders' => [
                'X-Amzn-Trace-Id' => $trace,
                'X-Forwarded-For' => $for,
                'X-Forwarded-Port' => $port,
                'X-Forwarded-Proto' => $proto,
            ],
            'queryStringParameters' => null,
            'multiValueQueryStringParameters' => null,
        ]);

        $this->assertSame('Root=1-7696740c-c075312a25f21abe1ca19805;foobar', $request->serverVariables['HTTP_X_AMZN_TRACE_ID']);
        $this->assertSame('70.132.20.166', $request->serverVariables['HTTP_X_FORWARDED_FOR']);
        $this->assertSame('443', $request->serverVariables['HTTP_X_FORWARDED_PORT']);
        $this->assertSame('https', $request->serverVariables['HTTP_X_FORWARDED_PROTO']);
    }

    public function test_api_gateway_v2_headers_are_handled()
    {
        $trace = 'Root=1-7696740c-c075312a25f21abe1ca19805;foobar';
        $for = '172.105.167.153,70.132.20.166';
        $port = '443';
        $proto = 'https';

        $request = FpmRequest::fromLambdaEvent([
            'version' => '2.0',
            'requestContext' => [
                'http' => [
                    'method' => 'GET',
                    'protocol' => 'HTTP/1.1',
                ],
            ],
            'headers' => [
                'x-amzn-trace-id' => $trace,
                'x-forwarded-for' => $for,
                'x-forwarded-port' => $port,
                'x-forwarded-proto' => $proto,
            ],
            'queryStringParameters' => null,
        ]);

        $this->assertSame('Root=1-7696740c-c075312a25f21abe1ca19805;foobar', $request->serverVariables['HTTP_X_AMZN_TRACE_ID']);
        $this->assertSame('172.105.167.153,70.132.20.166', $request->serverVariables['HTTP_X_FORWARDED_FOR']);
        $this->assertSame('443', $request->serverVariables['HTTP_X_FORWARDED_PORT']);
        $this->assertSame('https', $request->serverVariables['HTTP_X_FORWARDED_PROTO']);
    }

    public function test_api_gateway_v2_query_parameters_are_handled()
    {
        $request = FpmRequest::fromLambdaEvent([
            'version' => '2.0',
            'requestContext' => [
                'http' => [
                    'method' => 'GET',
                    'protocol' => 'HTTP/1.1',
                ],
            ],
            'queryStringParameters' => [
                'key1' => 'value1',
                'key2' => 'value2,value3',
            ],
        ]);

        $this->assertSame(
            http_build_query([
                'key1' => 'value1',
                'key2' => ['value2', 'value3'],
            ]),
            $request->serverVariables['QUERY_STRING']
        );
    }

    /**
     * @dataProvider rawQueryStrings
     */
    #[DataProvider('rawQueryStrings')]
    public function test_api_gateway_v2_query_parameters_are_read_from_the_raw_query_string($rawQueryString, $queryStringParameters, $expected)
    {
        $request = FpmRequest::fromLambdaEvent([
            'version' => '2.0',
            'requestContext' => [
                'http' => [
                    'method' => 'GET',
                    'path' => '/',
                    'protocol' => 'HTTP/1.1',
                ],
            ],
            'rawQueryString' => $rawQueryString,
            'queryStringParameters' => $queryStringParameters,
        ]);

        parse_str($request->serverVariables['QUERY_STRING'], $query);
        parse_str((string) parse_url($request->serverVariables['REQUEST_URI'], PHP_URL_QUERY), $uriQuery);

        $this->assertSame($expected, $query);
        $this->assertSame($expected, $uriQuery);
    }

    public static function rawQueryStrings()
    {
        return [
            'comma' => ['name=Otwell,+Taylor', ['name' => 'Otwell, Taylor'], ['name' => 'Otwell, Taylor']],
            'encoded comma' => ['name=Otwell%2C%20Taylor', ['name' => 'Otwell, Taylor'], ['name' => 'Otwell, Taylor']],
            'comma in a nested key' => ['filter[name]=a,b', ['filter[name]' => 'a,b'], ['filter' => ['name' => 'a,b']]],
            'comma in a list' => ['ids[]=1,2&ids[]=3', ['ids[]' => '1,2,3'], ['ids' => ['1,2', '3']]],
            'comma in a list of one' => ['ids[]=1,2', ['ids[]' => '1,2'], ['ids' => ['1,2']]],
            'nested list' => ['filter%5Btypes%5D%5B%5D=a&filter%5Btypes%5D%5B%5D=b', ['filter[types][]' => 'a,b'], ['filter' => ['types' => ['a', 'b']]]],
            'indexes' => ['filter[at][0]=&filter[at][1]=2026-01-31', ['filter[at][0]' => '', 'filter[at][1]' => '2026-01-31'], ['filter' => ['at' => ['', '2026-01-31']]]],
            'repeated key' => ['key=a&key=b', ['key' => 'a,b'], ['key' => ['a', 'b']]],
            'encoded delimiters' => ['q=a%26b%3Dc%2Bd', ['q' => 'a&b=c+d'], ['q' => 'a&b=c+d']],
            'equals sign in a value' => ['token=YQ==', ['token' => 'YQ=='], ['token' => 'YQ==']],
            'key without a value' => ['debug&page=2', ['debug' => '', 'page' => '2'], ['debug' => '', 'page' => '2']],
            'empty' => ['', null, []],
        ];
    }

    public function test_vapor_raw_query_string_server_variable_is_set_when_raw_query_string_is_present()
    {
        $request = FpmRequest::fromLambdaEvent([
            'version' => '2.0',
            'requestContext' => [
                'http' => [
                    'method' => 'GET',
                    'protocol' => 'HTTP/1.1',
                ],
            ],
            'rawQueryString' => 'key1=value1&key2[]=value2&key2[]=value3',
        ]);

        $this->assertSame(
            'key1=value1&key2[]=value2&key2[]=value3',
            $request->serverVariables['VAPOR_RAW_QUERY_STRING']
        );
    }

    public function test_vapor_raw_query_string_server_variable_is_not_set_when_raw_query_string_is_absent()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
        ]);

        $this->assertArrayNotHasKey('VAPOR_RAW_QUERY_STRING', $request->serverVariables);
    }

    public function test_load_balancer_headers_are_over_spoofed_headers()
    {
        $request = FpmRequest::fromLambdaEvent([
            'requestContext' => [
                'elb' => [
                    'targetGroupArn' => 'arn:aws:elasticloadbalancing:us-west-2:308264878215:targetgroup/vapor-staging/2aa8690968087e6e',
                ],
            ],
            'httpMethod' => 'GET',
            'multiValueQueryStringParameters' => [],
            'multiValueHeaders' => [
                'x-amzn-trace-id' => [
                    'foobar',
                    $trace = 'Root=1-7696740c-c075312a25f21abe1ca19805;foobar',
                ],
                'x-forwarded-for' => [
                    '8.8.8.8',
                    $for = '8.8.8.8, 172.105.167.153',
                ],
                'x-forwarded-port' => [
                    '69',
                    $port = '443',
                ],
                'x-forwarded-proto' => [
                    'http',
                    $proto = 'https',
                ],
            ],
        ]);

        $this->assertSame($trace, $request->serverVariables['HTTP_X_AMZN_TRACE_ID']);
        $this->assertSame($for, $request->serverVariables['HTTP_X_FORWARDED_FOR']);
        $this->assertSame($port, $request->serverVariables['HTTP_X_FORWARDED_PORT']);
        $this->assertSame($proto, $request->serverVariables['HTTP_X_FORWARDED_PROTO']);
    }

    public function test_request_content_length_is_numeric()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'headers' => [
                // ..
            ],
        ]);

        $this->assertSame(0, $request->getContentLength());

        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'headers' => [
                'content-length' => 1,
            ],
        ]);

        $this->assertSame(1, $request->getContentLength());

        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'headers' => [
                'content-length' => '1',
            ],
        ]);

        $this->assertSame(1, $request->getContentLength());

        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'headers' => [
                'content-length' => 'foo',
            ],
        ]);

        $this->assertSame(0, $request->getContentLength());
    }

    public function test_api_gateway_v1_request_time_is_set()
    {
        $epoch = Carbon::now()->getPreciseTimestamp(3);

        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'requestContext' => [
                'requestTimeEpoch' => $epoch,
            ],
        ]);

        $this->assertSame($epoch, $request->serverVariables['AWS_API_GATEWAY_REQUEST_TIME']);
    }

    public function test_api_gateway_v2_request_time_is_set()
    {
        $epoch = Carbon::now()->getPreciseTimestamp(3);

        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'requestContext' => [
                'timeEpoch' => $epoch,
            ],
        ]);

        $this->assertSame($epoch, $request->serverVariables['AWS_API_GATEWAY_REQUEST_TIME']);
    }

    public function test_elb_request_time_is_not_set()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
        ]);

        $this->assertArrayNotHasKey('AWS_API_GATEWAY_REQUEST_TIME', $request->serverVariables);
    }

    public function test_multi_value_cookie_header_preserves_all_cookies()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'multiValueHeaders' => [
                'Cookie' => [
                    'cookie_a=abc',
                    'cookie_b=def',
                ],
            ],
        ]);

        $this->assertSame('cookie_a=abc; cookie_b=def', $request->serverVariables['HTTP_COOKIE']);
    }

    public function test_api_gateway_rest_modern_tls_payload_preserves_all_cookies()
    {
        $request = FpmRequest::fromLambdaEvent([
            'resource' => '/{proxy+}',
            'path' => '/api/shared/auth/who-am-i-cookie',
            'httpMethod' => 'GET',
            'headers' => [
                'cookie' => 'cookie_b=refresh-value',
            ],
            'multiValueHeaders' => [
                'cookie' => [
                    'cookie_a=access-value',
                    'cookie_b=refresh-value',
                ],
            ],
            'requestContext' => [
                'protocol' => 'HTTP/1.1',
            ],
        ]);

        $this->assertSame(
            'cookie_a=access-value; cookie_b=refresh-value',
            $request->serverVariables['HTTP_COOKIE']
        );
    }

    public function test_api_gateway_rest_legacy_tls_payload_preserves_all_cookies()
    {
        $request = FpmRequest::fromLambdaEvent([
            'resource' => '/{proxy+}',
            'path' => '/api/shared/auth/who-am-i-cookie',
            'httpMethod' => 'GET',
            'headers' => [
                'cookie' => 'cookie_a=access-value; cookie_b=refresh-value',
            ],
            'multiValueHeaders' => [
                'cookie' => [
                    'cookie_a=access-value; cookie_b=refresh-value',
                ],
            ],
            'requestContext' => [
                'protocol' => 'HTTP/1.1',
            ],
        ]);

        $this->assertSame(
            'cookie_a=access-value; cookie_b=refresh-value',
            $request->serverVariables['HTTP_COOKIE']
        );
    }

    public function test_underscore_header_names_are_filtered_out()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'POST',
            'multiValueHeaders' => [
                'X-Vapor-Source-Ip' => ['5.6.7.8'],
                'X_Vapor_Source_Ip' => ['9.9.9.9'],
            ],
        ]);

        // The legitimate header should be set, spoofed underscore header should not override it
        $this->assertSame('5.6.7.8', $request->serverVariables['HTTP_X_VAPOR_SOURCE_IP']);
    }

    public function test_period_header_names_are_filtered_out()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'POST',
            'headers' => [
                'x-vapor-source-ip' => '5.6.7.8',
                'x.vapor.source.ip' => '9.9.9.9',
            ],
        ]);

        // The legitimate header should be set, spoofed period header should be filtered
        $this->assertSame('5.6.7.8', $request->serverVariables['HTTP_X_VAPOR_SOURCE_IP']);
    }

    public function test_x_forwarded_for_header_is_not_overridden_by_underscore_variant()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'multiValueHeaders' => [
                'X-Forwarded-For' => ['172.105.167.153'],
                'X_Forwarded_For' => ['7.7.7.7'],
            ],
        ]);

        $this->assertSame('172.105.167.153', $request->serverVariables['HTTP_X_FORWARDED_FOR']);
    }

    public function test_x_forwarded_port_header_is_not_overridden_by_underscore_variant()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'multiValueHeaders' => [
                'X-Forwarded-Port' => ['443'],
                'X_Forwarded_Port' => ['1337'],
            ],
        ]);

        $this->assertSame('443', $request->serverVariables['HTTP_X_FORWARDED_PORT']);
    }

    public function test_x_forwarded_proto_header_is_not_overridden_by_underscore_variant()
    {
        $request = FpmRequest::fromLambdaEvent([
            'httpMethod' => 'GET',
            'multiValueHeaders' => [
                'X-Forwarded-Proto' => ['https'],
                'X_Forwarded_Proto' => ['http'],
            ],
        ]);

        $this->assertSame('https', $request->serverVariables['HTTP_X_FORWARDED_PROTO']);
    }
}
