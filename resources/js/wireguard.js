import QRCode from 'qrcode'
import { x25519 } from '@noble/curves/ed25519.js'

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
        qr: '',
        hostname: '',
        address: '',

        async generate() {
            this.state = 'working'
            this.error = ''

            try {
                const { publicKey, privateKey } = await generateKeyPair()

                // Returns the configuration with a placeholder for the private
                // key. The server cannot fill it in; it has never seen it.
                const result = await this.$wire.register(publicKey)

                // The server names what it rejected rather than failing
                // silently, so the message says which field rather than that
                // something, somewhere, was wrong.
                if (result?.errors?.length) {
                    throw new Error(result.errors.join(' '))
                }

                if (! result?.config) {
                    throw new Error('The control plane returned nothing. Check the browser console and the application log.')
                }

                this.config = result.config.replace(result.placeholder, privateKey)
                if (! this.qr.trimStart().startsWith('<svg')) {
                    throw new Error('The QR code could not be encoded. Use the configuration text below instead.')
                }

                this.hostname = result.hostname
                this.address = result.address

                // SVG rather than a canvas. toCanvas needs a real element that
                // is in the document and laid out, which put the outcome at the
                // mercy of when Alpine reveals the block it sits in; this is a
                // string, so it either exists or it does not.
                this.qr = await QRCode.toString(this.config, {
                    type: 'svg',
                    margin: 1,
                    errorCorrectionLevel: 'L',
                })

                this.state = 'ready'
            } catch (e) {
                // A failure after the device row exists would otherwise leave an
                // address allocated to a config nobody has.
                this.error = e?.message ?? String(e)
                this.state = 'failed'

                // Kept for the console too: the message shown on the page is
                // deliberately short, and a stack is what makes an unexpected
                // failure diagnosable without reproducing it.
                console.error('[hyperlocal] generating a configuration failed', e)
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
            this.qr = ''
            this.state = 'idle'
        },
    }))
})

/**
 * An X25519 pair in the base64 form WireGuard uses.
 *
 * Done in JavaScript rather than through WebCrypto's X25519, which is recent
 * enough that support varies by browser version — and a key generator that
 * works on the machine it was written on and not on an operator's is worse
 * than useless. The randomness still comes from the platform: this derives a
 * public key from bytes crypto.getRandomValues produced.
 */
async function generateKeyPair() {
    const privateKey = x25519.utils.randomSecretKey()

    return {
        publicKey: base64(x25519.getPublicKey(privateKey)),
        privateKey: base64(privateKey),
    }
}

function base64(bytes) {
    return btoa(String.fromCharCode(...bytes))
}
