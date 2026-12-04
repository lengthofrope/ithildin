export interface WebAuthnJsonResponse {
    redirect?: string;
    errors?: Record<string, string[]>;
}

export interface JsonCapablePublicKeyCredential {
    parseRequestOptionsFromJSON(options: unknown): PublicKeyCredentialRequestOptions;
    parseCreationOptionsFromJSON(options: unknown): PublicKeyCredentialCreationOptions;
}

/**
 * Shared plumbing of the WebAuthn ceremonies on the sign-in screens: JSON posts with the CSRF token, browser
 * support detection and the status line next to the button.
 */
export abstract class SecurityKeyCeremony {
    /**
     * @param root the element carrying the endpoint URLs and messages as data attributes
     * @param csrfToken the CSRF token sent with every request
     * @param win the window used for credentials, fetch and navigation
     */
    constructor(
        protected readonly root: HTMLElement,
        protected readonly csrfToken: string,
        protected readonly win: Window,
    ) {}

    /**
     * Post a JSON body with the CSRF token and return the status and decoded JSON answer; a body that is not JSON,
     * such as an expired-session page, decodes to an empty object.
     */
    protected async post(url: string, body: unknown): Promise<{ status: number; body: WebAuthnJsonResponse & Record<string, unknown> }> {
        const response = await this.win.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.csrfToken },
            body: JSON.stringify(body),
        });

        const answer = await response.json().catch(() => ({}));

        return { status: response.status, body: answer };
    }

    /**
     * Whether the browser can parse WebAuthn JSON options and run the ceremony.
     */
    protected isSupported(): boolean {
        const api = this.credentialApi();

        return typeof api?.parseRequestOptionsFromJSON === 'function' && typeof api?.parseCreationOptionsFromJSON === 'function';
    }

    /**
     * The window's PublicKeyCredential constructor, when the browser has one.
     */
    protected credentialApi(): JsonCapablePublicKeyCredential | undefined {
        return (this.win as unknown as { PublicKeyCredential?: JsonCapablePublicKeyCredential }).PublicKeyCredential;
    }

    /**
     * Write a message into the status line.
     */
    protected report(message: string): void {
        const status = this.root.querySelector<HTMLElement>('[data-security-key-status]');

        if (status !== null) {
            status.textContent = message;
        }
    }

    /**
     * Pick the server-rendered text for a state, falling back to the English default.
     */
    protected message(state: string, fallback: string): string {
        return this.root.dataset[`message${state.charAt(0).toUpperCase()}${state.slice(1)}`] ?? fallback;
    }
}
