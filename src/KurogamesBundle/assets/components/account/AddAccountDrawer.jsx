import FormDrawer from "@GamesBundle/components/FormDrawer";
import CaptchaStep from "@GamesBundle/components/account/CaptchaStep";
import CredentialsStep from "@GamesBundle/components/account/CredentialsStep";
import useLoginWizard from "@GamesBundle/components/account/useLoginWizard";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import React, { useEffect } from "react";

/**
 * Kuro Games account: email + password login through the launcher SDK, with a GeeTest captcha step when Kuro asks
 * for one. There is no token paste flow: onSubmit and loading are unused (same props as the other providers).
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

    return (
        <FormDrawer
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add Kuro Games Account"}
            open={open}
            onClose={handleClose}
        >
            {step === "captcha" && loginSessionId ? (
                <CaptchaStep
                    frameUrl={api.accounts().getGeetestFrameUrl(loginSessionId)}
                    onSuccess={wizard.submitCaptcha}
                    submitting={wizard.loading}
                    onBack={wizard.back}
                    onCancel={handleClose}
                />
            ) : (
                <CredentialsStep
                    wizard={wizard}
                    provider="Kuro Games"
                    description="Your credentials are sent only to the login server of Kuro Games, as the game launcher does, and your password is never stored. Accounts linked only through Google, Apple, Steam or PSN, without a Kuro password, may not work."
                    reloginAccount={reloginAccount}
                    onCancel={handleClose}
                />
            )}
        </FormDrawer>
    );
}
