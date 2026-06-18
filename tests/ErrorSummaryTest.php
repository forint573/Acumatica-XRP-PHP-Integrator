<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Tests;

use Megzo\Acumatica\Exceptions\AcumaticaException;
use PHPUnit\Framework\TestCase;

final class ErrorSummaryTest extends TestCase
{
    public function testEmptyBodyReturnsEmpty(): void
    {
        $this->assertSame('', AcumaticaException::summarize(''));
        $this->assertSame('', AcumaticaException::summarize(null));
    }

    public function testExtractsTopLevelExceptionMessage(): void
    {
        $body = '{"exceptionMessage":"Error: \'Customer\' cannot be empty.","message":"An error occurred."}';
        $this->assertStringContainsString("'Customer' cannot be empty.", AcumaticaException::summarize($body));
    }

    public function testExtractsPerFieldContractError(): void
    {
        // Failed Customer PUT: the real reason hangs off the offending field, not `message`.
        $body = '{"message":"Inserting \'Customer\' record raised at least one error. Please review the errors.",'
              . '"CustomerClass":{"value":"NAT","error":"Customer Class \'NAT\' cannot be found in the system."}}';
        $out  = AcumaticaException::summarize($body);
        $this->assertStringContainsString('CustomerClass:', $out);
        $this->assertStringContainsString("cannot be found", $out);
    }

    public function testFollowsNestedInnerExceptionOn500(): void
    {
        // HTTP 500: outer message is a useless wrapper; the cause is in innerException.
        $body = '{"message":"An error has occurred.","exceptionMessage":"Operation failed.",'
              . '"innerException":{"exceptionMessage":"Cannot generate the next number for the SOORDER sequence."}}';
        $out  = AcumaticaException::summarize($body);
        $this->assertStringContainsString('Operation failed.', $out);
        $this->assertStringContainsString('SOORDER', $out);
    }

    public function testExtractsModelStateValidation(): void
    {
        $body = '{"message":"The request is invalid.","modelState":{"OrderType":["\'Order Type\' cannot be empty."]}}';
        $out  = AcumaticaException::summarize($body);
        $this->assertStringContainsString('OrderType:', $out);
    }

    public function testExtractsOauthError(): void
    {
        $body = '{"error":"invalid_grant","error_description":"The user name or password is incorrect."}';
        $this->assertStringContainsString('password is incorrect', AcumaticaException::summarize($body));
    }

    public function testRedactsCredentialShapedContent(): void
    {
        // A fronting proxy could reflect the POSTed token form-body in a non-JSON error page.
        $body = 'grant_type=password&client_secret=SuperSecret123&password=hunter2&username=svc';
        $out  = AcumaticaException::summarize($body);
        $this->assertStringNotContainsString('SuperSecret123', $out);
        $this->assertStringNotContainsString('hunter2', $out);
        $this->assertStringContainsString('[REDACTED]', $out);
        $this->assertStringContainsString('username=svc', $out); // non-secret preserved
    }

    public function testRedactsBearerToken(): void
    {
        $out = AcumaticaException::summarize('Unauthorized. Authorization: Bearer eyJ0eXA.abc-123_DEF rejected');
        $this->assertStringNotContainsString('eyJ0eXA.abc-123_DEF', $out);
        $this->assertStringContainsString('[REDACTED]', $out);
    }

    public function testNonJsonBodyIsReturnedTrimmed(): void
    {
        $out = AcumaticaException::summarize("  <html><body>500 Server Error</body></html>  ");
        $this->assertStringContainsString('Server Error', $out);
    }

    public function testCapsLength(): void
    {
        $out = AcumaticaException::summarize('{"exceptionMessage":"' . str_repeat('x', 5000) . '"}', 100);
        $this->assertLessThanOrEqual(100, mb_strlen($out));
    }
}
