import FormDrawer from "@GamesBundle/components/FormDrawer";
import TencentCaptchaFrame from "@ElementagamesBundle/components/account/TencentCaptchaFrame";
import CaptchaStep from "@GamesBundle/components/account/CaptchaStep";
import CredentialsStep from "@GamesBundle/components/account/CredentialsStep";
import useLoginWizard from "@GamesBundle/components/account/useLoginWizard";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import React, { useEffect } from "react";

/**
 * Elementa Games account: email + password login, with a Tencent captcha step when the login server asks for one.
 * There is no token paste flow: onSubmit and loading are unused (same props as the other providers).
 */
export default function AddAccountDrawer({ open, onCancel, onLoginSuccess, reloginAccount = null }) {
    const api = useBackendApi();
    const wizard = useLoginWizard({ api, reloginAccount, onLoginSuccess });
    const { step, loginSessionId, reset: resetWizard } = wizard;

    useEffect(() => {
        if (open) {
            resetWizard();
        }
    }, [open, reloginAccount, resetWizard]);

    const handleClose = () => {
        resetWizard();
        onCancel();
    };

    // The server ends the pending login on any refusal of the retry (wrong password, expired login...) except an
    // outage (502): go back to the credentials instead of offering a captcha for a login that no longer exists
    const handleCaptchaSolved = (captchaPayload) => {
        if (!loginSessionId) {
            return;
        }
        wizard.run(
            api.withErrorHandling().accounts().loginCaptcha({
                login_session_id: loginSessionId,
                captcha: captchaPayload,
            }).catch((error) => {
                if (error?.response && error.response.status !== 502) {
                    wizard.back();
                }
                throw error;
            })
        );
    };

    return (
        <FormDrawer
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add Elementa Games Account"}
            open={open}
            onClose={handleClose}
        >
            {step === "captcha" && loginSessionId ? (
                <CaptchaStep
                    FrameComponent={TencentCaptchaFrame}
                    frameUrl={api.accounts().getCaptchaFrameUrl(loginSessionId)}
                    onSuccess={handleCaptchaSolved}
                    submitting={wizard.loading}
                    onBack={wizard.back}
                    onCancel={handleClose}
                />
            ) : (
                <CredentialsStep
                    wizard={wizard}
                    provider="Elementa Games"
                    description="Your credentials are sent only to the login server of Elementa (login.elementagames.com), and your password is never stored. The first sign-in from this site usually asks for a captcha, later re-logins of the same account normally do not. Accounts created with Google, Apple or Facebook need a password set in the Elementa User Center (usercenter.elementagames.com) first."
                    reloginAccount={reloginAccount}
                    onCancel={handleClose}
                />
            )}
        </FormDrawer>
    );
}
