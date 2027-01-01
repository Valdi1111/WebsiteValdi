import { useCallback, useRef, useState } from "react";

/**
 * Shared state machine of the direct-login wizard: credentials -> captcha or email code -> authenticated.
 *
 * - `captcha_required` moves to the "captcha" step, `email_verification_required` to the "email_code" one, and
 *   `authenticated` resets the wizard and calls onLoginSuccess.
 * - `reset` starts again from nothing, `back` goes to the credentials and keeps the email typed before.
 *
 * @param {{ api: Object, reloginAccount: ?Object, onLoginSuccess?: Function }} options
 */
export default function useLoginWizard({ api, reloginAccount = null, onLoginSuccess }) {
    const [step, setStep] = useState("credentials");
    const [loginSessionId, setLoginSessionId] = useState(null);
    const [loading, setLoading] = useState(false);
    // Email (or username) of the login in progress
    const [email, setEmail] = useState(null);
    // When the last email code was sent (ms)
    const [codeSentAt, setCodeSentAt] = useState(null);

    // Always call the latest callback without re-creating the handlers below
    const onLoginSuccessRef = useRef(onLoginSuccess);
    onLoginSuccessRef.current = onLoginSuccess;

    const back = useCallback(() => {
        setStep("credentials");
        setLoginSessionId(null);
        setLoading(false);
        setCodeSentAt(null);
    }, []);

    const reset = useCallback(() => {
        back();
        setEmail(null);
    }, [back]);

    const handleStepResult = useCallback((data) => {
        if (!data) {
            return;
        }
        const sessionId = data.login_session_id ?? data.loginSessionId;
        if (sessionId) {
            setLoginSessionId(sessionId);
        }

        if (data.status === "captcha_required") {
            setStep("captcha");
        } else if (data.status === "email_verification_required") {
            setStep("email_code");
            setCodeSentAt(Date.now());
        } else if (data.status === "authenticated") {
            reset();
            onLoginSuccessRef.current?.(data.account);
        }
    }, [reset]);

    /**
     * Runs a login API call: handles the loading flag and forwards the step result.
     * Errors are already displayed by the API error handling.
     */
    const run = useCallback((promise) => {
        setLoading(true);
        return promise
            .then((res) => handleStepResult(res.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [handleStepResult]);

    const start = useCallback((payload) => {
        setEmail(payload.email ?? payload.account ?? null);

        return run(
            reloginAccount
                ? api.withErrorHandling().accounts().reloginStart(reloginAccount.id, payload)
                : api.withErrorHandling().accounts().loginStart(payload)
        );
    }, [api, reloginAccount, run]);

    const submitCaptcha = useCallback((captchaPayload) => {
        if (!loginSessionId) {
            return;
        }
        run(api.withErrorHandling().accounts().loginCaptcha({
            login_session_id: loginSessionId,
            captcha: captchaPayload,
        }));
    }, [api, loginSessionId, run]);

    const verifyCode = useCallback((code) => {
        if (!loginSessionId) {
            return;
        }
        run(api.withErrorHandling().accounts().loginVerifyEmail({
            login_session_id: loginSessionId,
            code,
        }));
    }, [api, loginSessionId, run]);

    const resendCode = useCallback(() => {
        if (!loginSessionId) {
            return;
        }
        run(api.withErrorHandling().accounts().loginResendEmail({
            login_session_id: loginSessionId,
        }));
    }, [api, loginSessionId, run]);

    return { step, loginSessionId, loading, email, codeSentAt, run, start, submitCaptcha, verifyCode, resendCode, back, reset };
}
