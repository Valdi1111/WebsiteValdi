<?php

namespace App\ElementagamesBundle\Service;

use Symfony\Component\HttpFoundation\Response;

/**
 * Iframe page hosting the Tencent Captcha widget of the Elementa login (verifier "tianyuIntl").
 *
 * Same contract as the GeeTest frame of GamesBundle, with its own message types: the page posts
 * TCAPTCHA_READY / TCAPTCHA_SUCCESS {ticket, randstr} / TCAPTCHA_CLOSE / TCAPTCHA_ERROR {message} to the parent
 * (same origin only) and shows the widget again on TCAPTCHA_OPEN. Fallback tickets that the widget makes up when it
 * cannot run (`trerror_…`, `errcap_…`) are reported as errors, never as a success.
 */
class TencentCaptchaFrameRenderer
{
    public const string SCRIPT_URL = 'https://ca.turing.captcha.qcloud.com/TJNCaptcha-global.js';

    /**
     * @param array<string, mixed> $captchaConfig captcha configuration stored in the login session ({app_id})
     */
    public function createFrameResponse(array $captchaConfig): Response
    {
        return new Response($this->renderFrameHtml((string) ($captchaConfig['app_id'] ?? '')), Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function renderFrameHtml(string $appId): string
    {
        $jsonAppId = json_encode($appId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        $scriptUrl = htmlspecialchars(self::SCRIPT_URL, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="referrer" content="no-referrer" />
    <title>Security Verification</title>
    <style>
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            background: transparent;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #8c8c8c;
            font-size: 13px;
        }
        .status-container {
            text-align: center;
            padding: 16px;
        }
        .retry-btn {
            margin-top: 10px;
            padding: 6px 16px;
            border-radius: 6px;
            border: 1px solid #1677ff;
            background: #1677ff;
            color: #ffffff;
            cursor: pointer;
            font-size: 13px;
            display: none;
        }
        .retry-btn:hover {
            background: #4096ff;
        }
    </style>
    <script src="{$scriptUrl}"></script>
</head>
<body>
    <div class="status-container">
        <div id="status-text">Initializing security verification...</div>
        <button id="retry-btn" class="retry-btn" type="button">Show Captcha / Retry</button>
    </div>
    <script>
        (function () {
            const appId = {$jsonAppId};
            const statusText = document.getElementById("status-text");
            const retryBtn = document.getElementById("retry-btn");
            let captcha = null;

            function notifyParent(type, payload) {
                if (window.parent && window.parent !== window) {
                    window.parent.postMessage({ type: type, payload: payload || null }, window.location.origin);
                }
            }

            function showRetry(message) {
                statusText.textContent = message;
                retryBtn.style.display = "inline-block";
            }

            function onResult(res) {
                if (!res || Number(res.ret) === 2) {
                    showRetry("Verification window closed. Click below to reopen.");
                    notifyParent("TCAPTCHA_CLOSE");
                    return;
                }
                const ticket = typeof res.ticket === "string" ? res.ticket : "";
                const fallback = ticket.indexOf("trerror_") === 0 || ticket.indexOf("errcap_") === 0;
                if (Number(res.ret) !== 0 || ticket === "" || res.errorCode || fallback) {
                    showRetry("Verification encountered an error. Click below to retry.");
                    notifyParent("TCAPTCHA_ERROR", { message: "Captcha error " + (res.errorCode || res.ret) });
                    return;
                }
                statusText.textContent = "Verification completed. Submitting...";
                retryBtn.style.display = "none";
                notifyParent("TCAPTCHA_SUCCESS", { ticket: ticket, randstr: res.randstr || "" });
            }

            function showCaptcha() {
                if (typeof window.TencentCaptcha !== "function") {
                    showRetry("Failed to load the captcha script. Check the network or an ad blocker, then retry.");
                    notifyParent("TCAPTCHA_ERROR", { message: "TencentCaptcha is not available" });
                    return;
                }
                retryBtn.style.display = "none";
                statusText.textContent = "Please complete the verification challenge...";
                try {
                    if (!captcha) {
                        captcha = new window.TencentCaptcha(appId, onResult, { userLanguage: "en" });
                    }
                    captcha.show();
                    notifyParent("TCAPTCHA_READY");
                } catch (err) {
                    captcha = null;
                    showRetry("Could not open the captcha. Click below to retry.");
                    notifyParent("TCAPTCHA_ERROR", { message: String(err) });
                }
            }

            retryBtn.addEventListener("click", showCaptcha);

            window.addEventListener("message", function (event) {
                if (event.origin === window.location.origin && event.data && event.data.type === "TCAPTCHA_OPEN") {
                    showCaptcha();
                }
            });

            showCaptcha();
        })();
    </script>
</body>
</html>
HTML;
    }
}
