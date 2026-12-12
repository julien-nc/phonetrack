/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { setPaintPropertyAndRepaint } from '../mapUtils.js'

export default {
	watch: {
		borderColor(newVal) {
			if (this.map.getLayer(this.borderLayerId)) {
				setPaintPropertyAndRepaint(this.map, this.borderLayerId, 'line-color', newVal)
			}
		},
	},
}
