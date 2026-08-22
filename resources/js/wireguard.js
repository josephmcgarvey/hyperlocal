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
        notice: '',
        config: '',
        qr: '',
        hostname: '',
        address: '',

        async generate() {
            // Registering allocates an address and creates a device, so a
            // second click would create a second one. Earlier versions did
            // exactly that and left a trail of duplicates to clean up.
            if (this.state === 'working' || this.state === 'ready') {
                return
            }

            this.state = 'working'
            this.error = ''
            this.notice = ''

            try {
                const { publicKey, privateKey } = await generateKeyPair()

                const result = await this.$wire.register(publicKey)

                // The server names what it rejected rather than failing
                // silently, so the message says which field.
                if (result?.errors?.length) {
                    throw new Error(result.errors.join(' '))
                }

                if (! result?.config) {
                    throw new Error('The control plane returned nothing. Check the browser console and the application log.')
                }

                this.config = result.config.replace(result.placeholder, privateKey)
                this.hostname = result.hostname
                this.address = result.address

                // The device is registered and the configuration is complete by
                // this point. A QR code is a convenience for typing it into a
                // phone, so failing to draw one must not discard the thing that
                // was actually produced — nor strand the device that now exists.
                this.qr = await encodeQr(this.config)

                if (! this.qr) {
                    this.notice = 'The QR code could not be drawn in this browser. Copy or download the configuration below instead — it is complete and ready to import.'
                }

                this.state = 'ready'
            } catch (e) {
                this.error = e?.message ?? String(e)
                this.state = 'failed'

                console.error('[hyperlocal] generating a configuration failed', e)
            }
        },

        async copy() {
            await navigator.clipboard.writeText(this.config)
            this.notice = 'Configuration copied.'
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

/**
 * The QR code as markup, or an empty string if it cannot be produced.
 *
 * Two attempts, because the library exposes two renderers and which of them
 * survives bundling has proved to be a question rather than a given. SVG is
 * preferred: it is a string, so it cannot be lost to a DOM morph the way pixels
 * painted into a canvas can. A data URL is the fallback, and an empty string
 * means the caller shows the configuration text on its own.
 */
async function encodeQr(text) {
    try {
        const svg = await QRCode.toString(text, { type: 'svg', margin: 1, errorCorrectionLevel: 'L' })

        if (typeof svg === 'string' && svg.trimStart().startsWith('<svg')) {
            return svg
        }

        console.warn('[hyperlocal] the SVG renderer returned something unexpected', svg)
    } catch (e) {
        console.warn('[hyperlocal] the SVG renderer failed', e)
    }

    try {
        const url = await QRCode.toDataURL(text, { margin: 1, errorCorrectionLevel: 'L', width: 320 })

        if (typeof url === 'string' && url.startsWith('data:image')) {
            return `<img src="${url}" alt="Configuration QR code" width="320" height="320">`
        }

        console.warn('[hyperlocal] the data URL renderer returned something unexpected', url)
    } catch (e) {
        console.warn('[hyperlocal] the data URL renderer failed', e)
    }

    return ''
}

function base64(bytes) {
    return btoa(String.fromCharCode(...bytes))
}
