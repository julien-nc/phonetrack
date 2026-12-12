<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div ref="qrcodediv" />
</template>

<script>
// kjua-svg is only needed when a QR code is actually displayed, keep it out
// of the eagerly loaded chunks and cache the module promise for later renders
let kjuaPromise = null
function loadKjua() {
	if (kjuaPromise === null) {
		kjuaPromise = import('kjua-svg').then((module) => module.default)
	}
	return kjuaPromise
}

export default {
	name: 'QRCode',

	components: {
	},

	props: {
		link: {
			type: String,
			required: true,
		},

		render: {
			type: String,
			default: 'image',
			validator(value) {
				return ['image', 'canvas', 'svg'].includes(value)
			},
		},

		fgcolor: {
			type: String,
			default: 'black',
		},

		bgcolor: {
			type: String,
			default: 'white',
		},

		rounded: {
			type: Number,
			default: 0,
			validator(value) {
				return (value >= 0 && value <= 100)
			},
		},

		size: {
			type: Number,
			default: 200,
		},

		imageUrl: {
			type: String,
			default: null,
		},

		label: {
			type: String,
			default: null,
		},
	},

	data() {
		return {
		}
	},

	watch: {
		link(val) {
			this.genQRCode()
		},
	},

	mounted() {
		this.genQRCode()
	},

	methods: {
		async genQRCode() {
			const kjua = await loadKjua()
			if (this.imageUrl) {
				this.genQRCodeWithImage(kjua)
			} else {
				this.genPlainQRCode(kjua)
			}
		},

		genPlainQRCode(kjua) {
			const qr = kjua({
				text: this.link,
				crisp: false,
				render: this.render,
				minVersion: 6,
				ecLevel: 'H',
				size: this.size,
				back: this.bgcolor,
				fill: this.fgcolor,
				rounded: this.rounded,
				quiet: 1,
				mode: this.label ? 'label' : 'plain',
				mSize: 20,
				mPosX: 50,
				mPosY: 50,
				label: this.label,
			})
			this.$refs.qrcodediv.innerHTML = ''
			this.$refs.qrcodediv.appendChild(qr)
		},

		genQRCodeWithImage(kjua) {
			const img = new Image()
			// wait for the image to be loaded to generate the QRcode
			img.onload = () => {
				const qr = kjua({
					text: this.link,
					crisp: false,
					render: this.render,
					minVersion: 6,
					ecLevel: 'H',
					size: this.size,
					back: this.bgcolor,
					fill: this.fgcolor,
					rounded: this.rounded,
					quiet: 1,
					mode: 'image',
					mSize: 20,
					mPosX: 50,
					mPosY: 50,
					image: img,
					label: '',
				})
				this.$refs.qrcodediv.innerHTML = ''
				this.$refs.qrcodediv.appendChild(qr)
			}
			img.onerror = () => {
				const qr = kjua({
					text: this.link,
					crisp: false,
					render: this.render,
					minVersion: 6,
					ecLevel: 'H',
					size: this.size,
					back: this.bgcolor,
					fill: this.fgcolor,
					rounded: this.rounded,
					quiet: 1,
					mode: 'label',
					mSize: 10,
					mPosX: 50,
					mPosY: 50,
					image: null,
					label: 'Phonetrack',
					fontcolor: this.fgcolor,
				})
				this.$refs.qrcodediv.innerHTML = ''
				this.$refs.qrcodediv.appendChild(qr)
			}

			img.src = this.imageUrl
		},
	},
}
</script>
