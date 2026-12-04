interface WebAuthnJsonResponse {
    redirect?: string;
    errors?: Record<string, string[]>;
}

interface JsonCapablePublicKeyCredential {
    parseRequestOptionsFromJSON(options: unknown): PublicKeyCredentialRequestOptions;
}

/**
 * Runs the WebAuthn assertion ceremony of the sign-in second step against the standard JSON endpoints and
 * follows the redirect the server answers with.
 */
export class SecurityKeySignIn {
    /**
     * @param root the element carrying the endpoint URLs as data attributes
     * @param csrfToken the CSRF token sent with both requests
     * @param win the window used for credentials, fetch and navigation
     */
    constructor(
        private readonly root: HTMLElement,
        private readonly csrfToken: string,
        private readonly win: Window,
    ) {}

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
     * Post a JSON body with the CSRF token and return the status and decoded JSON answer.
     */
    private async post(url: string, body: unknown): Promise<{ status: number; body: WebAuthnJsonResponse & Record<string, unknown> }> {
        const response = await this.win.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.csrfToken },
            body: JSON.stringify(body),
        });

        return { status: response.status, body: await response.json() };
    }

    /**
     * Whether the browser can parse WebAuthn JSON options and run the ceremony.
     */
    private isSupported(): boolean {
        return typeof this.credentialApi()?.parseRequestOptionsFromJSON === 'function';
    }

    /**
     * The window's PublicKeyCredential constructor, when the browser has one.
     */
    private credentialApi(): JsonCapablePublicKeyCredential | undefined {
        return (this.win as unknown as { PublicKeyCredential?: JsonCapablePublicKeyCredential }).PublicKeyCredential;
    }

    /**
     * Whether the trust checkbox next to the code form is ticked.
     */
    private trustsDevice(): boolean {
        const id = this.root.dataset.trustInput ?? '';

        return this.win.document.getElementById(id) instanceof HTMLInputElement
            && (this.win.document.getElementById(id) as HTMLInputElement).checked;
    }

    /**
     * Write a message into the status line.
     */
    private report(message: string): void {
        const status = this.root.querySelector<HTMLElement>('[data-security-key-status]');

        if (status !== null) {
            status.textContent = message;
        }
    }

    /**
     * Pick the server-rendered text for a state, falling back to the English default.
     */
    private message(state: string, fallback: string): string {
        return this.root.dataset[`message${state.charAt(0).toUpperCase()}${state.slice(1)}`] ?? fallback;
    }
}
