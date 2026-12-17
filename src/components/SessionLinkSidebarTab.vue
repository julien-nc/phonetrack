<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="details-container">
		<h3>
			{{ t('phonetrack', 'Session links') }}
		</h3>
		<label for="token-field">{{ t('phonetrack', 'Session token') }}</label>
		<div class="line">
			<NcTextField
				id="token-field"
				:modelValue="session.token"
				:labelOutside="true"
				:title="session.token"
				:readonly="true">
				<template #icon>
					<KeyOutlineIcon :size="20" />
				</template>
			</NcTextField>
			<NcButton :title="t('phonetrack', 'Copy link to clipboard')"
				@click="onCopyToken">
				<template #icon>
					<ClipboardCheckOutlineIcon v-if="tokenCopied" class="success" :size="20" />
					<ContentCopyIcon v-else :size="20" />
				</template>
			</NcButton>
			<NcButton v-if="isSessionOwnedByCurrentUser"
				:title="t('phonetrack', 'Regenerate the session token')"
				@click="onRegenerateToken">
				<template #icon>
					<LockResetIcon :size="20" />
				</template>
			</NcButton>
		</div>
		<div v-for="(link, k) in links"
			:key="k"
			class="link">
			<hr>
			<label :for="'link-field-' + k">
				<NcAvatar v-if="link.imageUrl"
					:size="28"
					:url="link.imageUrl"
					:isNoUser="true"
					:hideStatus="true"
					:disableMenu="true"
					:disableTooltip="true" />
				{{ link.name }}
			</label>
			<div class="line">
				<NcTextField
					:id="'link-field-' + k"
					:modelValue="link.url"
					:labelOutside="true"
					:title="link.url"
					:readonly="true">
					<template #icon>
						<LinkVariantIcon :size="20" />
					</template>
				</NcTextField>
				<div class="buttons">
					<NcButton :title="t('phonetrack', 'Show link QrCode')"
						@click="showQrcodeForLink = k">
						<template #icon>
							<QrcodeIcon :size="20" />
						</template>
					</NcButton>
					<NcButton :title="t('phonetrack', 'Copy link to clipboard')"
						@click="onCopyLink(k)">
						<template #icon>
							<ClipboardCheckOutlineIcon v-if="link.copied" class="success" :size="20" />
							<ContentCopyIcon v-else :size="20" />
						</template>
					</NcButton>
				</div>
			</div>
		</div>
		<NcModal v-if="showQrcodeForLink"
			size="normal"
			@close="showQrcodeForLink = null">
			<div class="qrcode-modal-content">
				<div class="qrcode-wrapper">
					<QRCode render="svg"
						:link="links[showQrcodeForLink]?.url"
						:fgcolor="qrcodeColor"
						:imageUrl="links[showQrcodeForLink]?.imageUrl ?? defaultQrcodeImageUrl"
						:rounded="100" />
				</div>
				<hr>
				<p class="qrcode-explanation">
					{{ links[showQrcodeForLink]?.text ?? '' }}
				</p>
				<hr>
				<NcTextField
					:modelValue="links[showQrcodeForLink]?.url"
					:label="t('phonetrack', 'QRCode content')"
					:title="links[showQrcodeForLink]?.url"
					:readonly="true">
					<template #icon>
						<LinkVariantIcon :size="20" />
					</template>
				</NcTextField>
			</div>
		</NcModal>
	</div>
</template>

<script>
import ClipboardCheckOutlineIcon from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import QrcodeIcon from 'vue-material-design-icons/Qrcode.vue'
import ContentCopyIcon from 'vue-material-design-icons/ContentCopy.vue'
import LinkVariantIcon from 'vue-material-design-icons/LinkVariant.vue'
import KeyOutlineIcon from 'vue-material-design-icons/KeyOutline.vue'
import LockResetIcon from 'vue-material-design-icons/LockReset.vue'

import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import QRCode from './QRCode.vue'

import { generateUrl, imagePath } from '@nextcloud/router'
import { showError } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { getCurrentUser } from '@nextcloud/auth'
import { getComplementaryColor, hexToDarkerHex } from '../utils.js'

const HOST = window.location.protocol + '//' + window.location.host

export default {
	name: 'SessionLinkSidebarTab',

	components: {
		QrcodeIcon,
		ContentCopyIcon,
		ClipboardCheckOutlineIcon,
		LinkVariantIcon,
		KeyOutlineIcon,
		LockResetIcon,
		NcButton,
		NcModal,
		NcTextField,
		NcAvatar,
		QRCode,
	},

	props: {
		session: {
			type: Object,
			required: true,
		},

		settings: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			tokenCopied: false,
			qrcodeColor: OCA.Phonetrack.themeColorDark,
			// the svg api is dead, glory to the svg api
			defaultQrcodeImageUrl: generateUrl('/apps/phonetrack/svg/phonetrack_square_bg?color='
				+ hexToDarkerHex(getComplementaryColor(OCA.Phonetrack.themeColorDark)).replace('#', '')),

			showQrcodeForLink: null,
			links: this.makeLinks(),
		}
	},

	computed: {
		isSessionOwnedByCurrentUser() {
			return this.session.user === getCurrentUser()?.uid
		},
	},

	watch: {
		'session.token': function() {
			this.links = this.makeLinks()
		},
	},

	methods: {
		makeLinks() {
			const token = this.session.token
			return {
				public: {
					name: t('phonetrack', 'Public browser logging'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/publicWebLog/${token}/yourname?lineToggle=0&refresh=15&arrow=0&gradient=0&autozoom=1&tooltip=0&linewidth=4&pointradius=8&nbpoints=1000`,

					text: t('phonetrack', 'Visit this link with a web browser and check "Log my position in this session".'),
				},

				osmand: {
					name: t('phonetrack', 'OsmAnd'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/osmand/${token}/yourname?lat={0}&lon={1}&alt={4}&acc={3}&timestamp={2}&speed={5}&bearing={6}`,

					imageUrl: imagePath('phonetrack', 'ext_logos/osmand.png'),
					text: t('phonetrack', 'In OsmAnd, go to \'Plugins\' in the main menu, then activate \'Trip recording\' plugin and go to its settings.')
						+ ' ' + t('phonetrack', 'Copy the link below into the \'Online tracking web address\' field.'),
				},

				gpslogger: {
					name: t('phonetrack', 'GpsLogger GET and POST'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/gpslogger/${token}/yourname?lat=%LAT&lon=%LON&sat=%SAT&alt=%ALT&acc=%ACC&speed=%SPD&bearing=%DIR&timestamp=%TIMESTAMP&bat=%BATT`,

					imageUrl: imagePath('phonetrack', 'ext_logos/gpslogger.png'),
					text: t('phonetrack', 'In GpsLogger, go to \'Logging details\' in the sidebar menu, then activate \'Log to custom URL\'.')
						+ ' ' + t('phonetrack', 'Copy the link below into the \'URL\' field.'),
				},

				owntracks: {
					name: t('phonetrack', 'Owntracks (HTTP mode)'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/owntracks/${token}/yourname`,

					imageUrl: imagePath('phonetrack', 'ext_logos/owntracks.png'),
					text: t('phonetrack', 'In the Owntracks preferences menu, go to \'Connections\'.')
						+ ' ' + t('phonetrack', 'Change the connection Mode to \'Private HTTP\', Copy the link below into the \'Host\' field.')
						+ ' ' + t('phonetrack', 'Leave settings under \'Identification\' blank as they are not required.'),
				},

				ulogger: {
					name: t('phonetrack', 'Ulogger'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/ulogger/${token}/yourname`,

					imageUrl: imagePath('phonetrack', 'ext_logos/ulogger.png'),
					text: t('phonetrack', 'In Ulogger, go to settings menu and copy the link below into the \'Server URL\' field.')
						+ ' ' + t('phonetrack', 'Set \'User name\' and \'Password\' mandatory fields to any value as they will be ignored by PhoneTrack.')
						+ ' ' + t('phonetrack', 'Activate \'Live synchronization\'.'),
				},

				traccar: {
					name: t('phonetrack', 'Traccar'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/traccar/${token}/yourname`,

					imageUrl: imagePath('phonetrack', 'ext_logos/traccar.png'),
					text: t('phonetrack', 'In Traccar client, copy the link below into the \'server URL\' field.'),
				},

				opengts: {
					name: t('phonetrack', 'OpenGTS'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/opengts/${token}/yourname`,

					text: t('phonetrack', 'Use this link as the server URL in your OpenGTS compatible logging app.'),
				},

				overland: {
					name: t('phonetrack', 'Overland'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/overland/${token}/yourname`,

					text: t('phonetrack', 'Go to \'settings\' in the app.')
						+ ' ' + t('phonetrack', 'Copy the link below into the \'server address\' field.'),
				},

				locusmap: {
					name: t('phonetrack', 'Locus Map'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/log/locusmap/${token}/yourname`,

					imageUrl: imagePath('phonetrack', 'ext_logos/locusmap.png'),
					text: t('phonetrack', 'In LocusMap, copy the link below into the \'server URL\' field. It works with POST and GET methods.'),
				},

				httpget: {
					name: t('phonetrack', 'HTTP GET'),
					url: HOST + generateUrl('/apps/phonetrack')
						+ `/logGet/${token}/yourname?lat=LAT&lon=LON&alt=ALT&acc=ACC&bat=BAT&sat=SAT&speed=SPD&bearing=DIR&timestamp=TIME`,

					imageUrl: imagePath('phonetrack', 'ext_logos/get.png'),
					text: t('phonetrack', 'You can log with any other client with a simple HTTP request.')
						+ ' ' + t('phonetrack', 'Make sure the logging system sets values for at least \'timestamp\', \'lat\' and \'lon\' GET parameters.'),
				},
			}
		},

		onQrcodeClick(key) {
			console.debug('onQrcodeClick', key)
		},

		async onCopyLink(key) {
			const url = this.links[key].url
			try {
				await navigator.clipboard.writeText(url)
				this.links[key].copied = true
				setTimeout(() => {
					this.links[key].copied = false
				}, 5000)
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Link could not be copied to clipboard'))
			}
		},

		onRegenerateToken() {
			emit('rotate-session-token', { sessionId: this.session.id })
		},

		async onCopyToken() {
			const token = this.session.token
			try {
				await navigator.clipboard.writeText(token)
				this.tokenCopied = true
				setTimeout(() => {
					this.tokenCopied = false
				}, 5000)
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'The token could not be copied to clipboard'))
			}
		},
	},
}
</script>

<style scoped lang="scss">
.details-container {
	width: 100%;
	padding: 4px;
	display: flex;
	flex-direction: column;
	gap: 8px;

	h3 {
		font-weight: bold;
		text-align: center;
		margin-top: 0;
	}

	.line {
		display: flex;
		gap: 4px;
		align-items: end;
	}

	.success {
		color: var(--color-text-success);
	}

	.link {
		display: flex;
		flex-direction: column;
		gap: 4px;
		.buttons {
			display: flex;
			gap: 4px;
			justify-content: start;
		}
		hr {
			width: 100%;
		}
		label {
			display: flex;
			align-items: center;
			gap: 8px;
		}
	}
}

.qrcode-modal-content {
	margin: 12px;
	.qrcode-wrapper {
		display: flex;
		flex-direction: column;
		align-items: center;
	}
	.qrcode-explanation {
		overflow-wrap: anywhere;
		user-select: text;
	}
}
</style>
