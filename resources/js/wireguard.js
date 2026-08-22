import QRCode from 'qrcode'

/**
 * Builds a WireGuard configuration for a device that cannot run the agent.
 *
 * The key pair is generated here, in the browser, and only the public half is
 * sent. The control plane renders everything else and leaves a placeholder
 * where the private key belongs; this substitutes it locally. So the private
 * key exists on this page and on the device that scans the code, and has never
 * crossed the network or reached the database.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wireguardExport', () => ({
        state: 'idle',
        error: '',
        config: '',
        hostname: '',
        address: '',

        get supported() {
            return typeof crypto !== 'undefined' && !!crypto.subtle
        },

        async generate() {
            this.state = 'working'
            this.error = ''

            try {
                const { publicKey, privateKey } = await generateKeyPair()

                // Returns the configuration with a placeholder for the private
                // key. The server cannot fill it in; it has never seen it.
                const result = await this.$wire.register(publicKey)

                this.config = result.config.replace(result.placeholder, privateKey)
                this.hostname = result.hostname
                this.address = result.address

                await QRCode.toCanvas(this.$refs.qr, this.config, {
                    width: 320,
                    margin: 1,
                    errorCorrectionLevel: 'L',
                })

                this.state = 'ready'
            } catch (e) {
                // A failure after the device row exists would otherwise leave an
                // address allocated to a config nobody has.
                this.error = e?.message ?? String(e)
                this.state = 'failed'
            }
        },

        async copy() {
            await navigator.clipboard.writeText(this.config)
        },

        download() {
            const name = (this.hostname || 'hyperlocal').replace(/[^A-Za-z0-9_-]/g, '') + '.conf'
            const url = URL.createObjectURL(new Blob([this.config], { type: 'text/plain' }))
            const link = Object.assign(document.createElement('a'), { href: url, download: name })

            link.click()
            URL.revokeObjectURL(url)
        },

        /** Leaves nothing behind when the operator navigates away. */
        forget() {
            this.config = ''
            this.state = 'idle'

            if (this.$refs.qr) {
                this.$refs.qr.getContext('2d').clearRect(0, 0, this.$refs.qr.width, this.$refs.qr.height)
            }
        },
    }))
})

/**
 * An X25519 pair in the base64 form WireGuard uses.
 *
 * PKCS#8 wraps the 32-byte scalar in a fixed DER header, so the key is the last
 * 32 bytes. WebCrypto offers no raw export for a private key, which is why the
 * slice is necessary rather than merely convenient.
 */
async function generateKeyPair() {
    const pair = await crypto.subtle.generateKey({ name: 'X25519' }, true, ['deriveBits'])

    const rawPublic = await crypto.subtle.exportKey('raw', pair.publicKey)
    const pkcs8Private = await crypto.subtle.exportKey('pkcs8', pair.privateKey)

    return {
        publicKey: base64(new Uint8Array(rawPublic)),
        privateKey: base64(new Uint8Array(pkcs8Private).slice(-32)),
    }
}

function base64(bytes) {
    return btoa(String.fromCharCode(...bytes))
}
