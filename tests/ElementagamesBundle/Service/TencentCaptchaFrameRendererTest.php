<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\ElementagamesBundle\Service\TencentCaptchaFrameRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Iframe page of the Tencent captcha: its headers, the widget script, the app id embedded as JSON, and the messages it
 * posts to the games page. The page is parsed with the HTML5 parser of PHP, so a broken escape shows up as an extra
 * script element; the JavaScript itself is checked on its text.
 */
class TencentCaptchaFrameRendererTest extends TestCase
{
    /**
     * @return list<\Dom\Element>
     */
    private static function scripts(string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);

        return iterator_to_array($document->getElementsByTagName('script'), false);
    }

    private static function inlineScript(string $html): string
    {
        $scripts = self::scripts($html);
        self::assertCount(2, $scripts, 'The widget script and the inline script');

        return (string) $scripts[1]->textContent;
    }

    public function testTheFrameIsNeverCachedNorReferred(): void
    {
        $response = (new TencentCaptchaFrameRenderer())->createFrameResponse(['provider' => 'tencent', 'app_id' => '189907502']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('<meta name="referrer" content="no-referrer" />', (string) $response->getContent());
    }

    public function testTheGlobalTencentWidgetIsLoaded(): void
    {
        $scripts = self::scripts((new TencentCaptchaFrameRenderer())->renderFrameHtml('189907502'));

        self::assertSame('https://ca.turing.captcha.qcloud.com/TJNCaptcha-global.js', $scripts[0]->getAttribute('src'));
        self::assertSame(TencentCaptchaFrameRenderer::SCRIPT_URL, $scripts[0]->getAttribute('src'));
    }

    public function testTheAppIdIsEmbeddedAsAJsonString(): void
    {
        $script = self::inlineScript((new TencentCaptchaFrameRenderer())->createFrameResponse(['app_id' => '189907502'])->getContent());

        self::assertStringContainsString('const appId = "189907502";', $script);
        self::assertStringContainsString('new window.TencentCaptcha(appId, onResult', $script);
    }

    public function testAHostileAppIdCannotLeaveTheScript(): void
    {
        $renderer = new TencentCaptchaFrameRenderer();
        $html = $renderer->renderFrameHtml('</script><script>alert(document.domain)</script>"\'&');

        $script = self::inlineScript($html);
        self::assertSame(substr_count($renderer->renderFrameHtml('189907502'), '</script>'), substr_count($html, '</script>'), 'Only the closing tags of the page');
        self::assertStringNotContainsString('alert(document.domain)</script>', $html);
        self::assertStringContainsString('const appId = "\u003C\/script\u003E\u003Cscript\u003Ealert(document.domain)\u003C\/script\u003E\u0022\u0027\u0026";', $script);
    }

    public function testAMissingAppIdIsAnEmptyString(): void
    {
        self::assertStringContainsString('const appId = "";', self::inlineScript((new TencentCaptchaFrameRenderer())->createFrameResponse([])->getContent()));
    }

    public function testMessagesOnlyGoToAndComeFromTheSameOrigin(): void
    {
        $script = self::inlineScript((new TencentCaptchaFrameRenderer())->renderFrameHtml('189907502'));

        self::assertSame(1, substr_count($script, 'postMessage('), 'A single place posts to the parent');
        self::assertStringContainsString('window.parent.postMessage({ type: type, payload: payload || null }, window.location.origin);', $script);
        self::assertDoesNotMatchRegularExpression('/postMessage\([^;]*["\']\*["\']/', $script, 'Never to any origin');
        self::assertStringContainsString('event.origin === window.location.origin && event.data && event.data.type === "TCAPTCHA_OPEN"', $script);
    }

    public function testFallbackTicketsAreReportedAsErrorsBeforeAnySuccess(): void
    {
        $script = self::inlineScript((new TencentCaptchaFrameRenderer())->renderFrameHtml('189907502'));

        $errorCheck = strpos($script, 'ticket.indexOf("trerror_") === 0');
        $error = strpos($script, 'notifyParent("TCAPTCHA_ERROR", { message: "Captcha error "');
        $success = strpos($script, 'notifyParent("TCAPTCHA_SUCCESS", { ticket: ticket, randstr: res.randstr || "" });');
        self::assertIsInt($errorCheck);
        self::assertIsInt($error);
        self::assertIsInt($success);
        self::assertLessThan($error, $errorCheck, 'The fallback ticket leads to the error message');
        self::assertLessThan($success, $error, 'The error returns before the success message');
        self::assertMatchesRegularExpression('/TCAPTCHA_ERROR", \{ message: "Captcha error " \+ \(res\.errorCode \|\| res\.ret\) \}\);\s*return;/', $script);
        // The close button of the widget (ret 2) is not a success either
        self::assertStringContainsString('Number(res.ret) === 2', $script);
    }
}
