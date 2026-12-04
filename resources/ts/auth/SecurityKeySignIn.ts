import { SecurityKeyCeremony, type JsonCapablePublicKeyCredential, type WebAuthnJsonResponse } from './SecurityKeyCeremony';

/**
 * Runs the WebAuthn assertion ceremony of the sign-in second step against the standard JSON endpoints and
 * follows the redirect the server answers with.
 */
export class SecurityKeySignIn extends SecurityKeyCeremony {
    /**
     * Start the ceremony when the security key button is pressed.
     */
    bind(): void {
        this.root.querySelector<HTMLButtonElement>('[data-security-key]')?.addEventListener('click', () => {
            void this.run();
        });
    }

    /**
     * Fetch the options, ask the authenticator for an assertion and post it, reporting any failure in the status line.
     */
    private async run(): Promise<void> {
        if (!this.isSupported()) {
            this.report(this.message('unsupported', 'This browser cannot use security keys.'));

            return;
        }

        this.report(this.message('waiting', 'Waiting for your security key...'));

        try {
            const options = await this.post(this.root.dataset.optionsUrl ?? '', {});

            if (options.status !== 200) {
                this.finish(options);

                return;
            }

            const credential = await this.win.navigator.credentials.get({
                publicKey: (this.credentialApi() as JsonCapablePublicKeyCredential).parseRequestOptionsFromJSON(options.body),
            });

            if (credential === null) {
                this.report(this.message('failed', 'The security key was not accepted.'));

                return;
            }

            const result = await this.post(this.root.dataset.verifyUrl ?? '', {
                credential: (credential as PublicKeyCredential & { toJSON(): unknown }).toJSON(),
                trust_device: this.trustsDevice(),
            });

            this.finish(result);
        } catch {
            this.report(this.message('cancelled', 'The security key was cancelled or timed out.'));
        }
    }

    /**
     * Follow the redirect of a successful or expired sign-in, or show the first validation error.
     */
    private finish(result: { status: number; body: WebAuthnJsonResponse }): void {
        if (result.body.redirect !== undefined) {
            this.win.location.assign(result.body.redirect);

            return;
        }

        this.report(result.body.errors?.credential?.[0] ?? this.message('failed', 'The security key was not accepted.'));
    }

    /**
     * Whether the trust checkbox next to the code form is ticked.
     */
    private trustsDevice(): boolean {
        const id = this.root.dataset.trustInput ?? '';

        return this.win.document.getElementById(id) instanceof HTMLInputElement
            && (this.win.document.getElementById(id) as HTMLInputElement).checked;
    }
}
