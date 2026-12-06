<?php

namespace Tests\Unit;

use App\Services\Storage\SigV4;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The signer of the S3 requests and links (App\Services\Storage\SigV4), with the examples of
 * the AWS documentation for Signature Version 4 of Amazon S3: "Authenticating Requests: Using
 * Query Parameters" and "Examples: Signature Calculations" (header-based signing).
 */
class SigV4Test extends TestCase
{
    private const ACCESS_KEY = 'AKIAIOSFODNN7EXAMPLE';

    private const SECRET_KEY = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    private const HOST = 'examplebucket.s3.amazonaws.com';

    private function signer(): SigV4
    {
        return new SigV4(self::ACCESS_KEY, self::SECRET_KEY, 'us-east-1');
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2013-05-24T00:00:00Z');
    }

    public function test_a_presigned_get_agrees_with_the_aws_example(): void
    {
        $url = $this->signer()->presign('GET', self::HOST, '/test.txt', 86400, $this->at());

        $this->assertSame('https://examplebucket.s3.amazonaws.com/test.txt'
            .'?X-Amz-Algorithm=AWS4-HMAC-SHA256'
            .'&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
            .'&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host'
            .'&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url);
    }

    public function test_a_signed_get_object_agrees_with_the_aws_example(): void
    {
        $headers = ['Host' => self::HOST, 'Range' => 'bytes=0-9', 'x-amz-content-sha256' => SigV4::EMPTY_PAYLOAD, 'x-amz-date' => '20130524T000000Z'];

        $this->assertSame('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, '
            .'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, '
            .'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $this->signer()->authorization('GET', '/test.txt', [], $headers, SigV4::EMPTY_PAYLOAD, $this->at()));
    }

    public function test_a_signed_put_object_encodes_the_path_as_the_aws_example(): void
    {
        $payload = hash('sha256', 'Welcome to Amazon S3.');
        $headers = [
            'Date' => 'Fri, 24 May 2013 00:00:00 GMT',
            'Host' => self::HOST,
            'x-amz-date' => '20130524T000000Z',
            'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
            'x-amz-content-sha256' => $payload,
        ];

        $this->assertSame('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, '
            .'SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class, '
            .'Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
            $this->signer()->authorization('PUT', '/test$file.text', [], $headers, $payload, $this->at()));
    }

    public function test_a_signed_request_with_a_query_agrees_with_the_aws_examples(): void
    {
        // GET Bucket Lifecycle: a query parameter with no value.
        $lifecycle = $this->signer()->headers('GET', self::HOST, '/', ['lifecycle' => ''], $this->at());
        $this->assertSame(['Host' => self::HOST, 'X-Amz-Content-Sha256' => SigV4::EMPTY_PAYLOAD, 'X-Amz-Date' => '20130524T000000Z'], array_diff_key($lifecycle, ['Authorization' => 1]));
        $this->assertStringEndsWith('SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', $lifecycle['Authorization']);

        // GET Bucket (List Objects): the parameters are signed in the order of their names.
        $list = $this->signer()->headers('GET', self::HOST, '/', ['prefix' => 'J', 'max-keys' => '2'], $this->at());
        $this->assertStringEndsWith('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $list['Authorization']);
    }

    public function test_the_path_and_the_query_use_percent_encoding_one_time(): void
    {
        $this->assertSame('/acme-photos/2026/a%20b%2Bc%C3%A9.jpg', SigV4::encodePath('/acme-photos/2026/a b+cé.jpg'));
        $this->assertSame('continuation-token=a%2Fb%3D&delimiter=%2F&list-type=2&prefix=my%20photos%2F', SigV4::canonicalQuery([
            'list-type' => '2', 'prefix' => 'my photos/', 'delimiter' => '/', 'continuation-token' => 'a/b=',
        ]));

        // A link to an object with a space in its name has "%20" in the path, not "+".
        $url = $this->signer()->presign('PUT', 's3.host.example', '/acme-photos/new file.txt', 900, $this->at());
        $this->assertStringStartsWith('https://s3.host.example/acme-photos/new%20file.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&', $url);
        $this->assertStringContainsString('&X-Amz-Expires=900&', $url);
    }
}
