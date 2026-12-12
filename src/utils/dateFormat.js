/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Native date formatting helpers, replacing @nextcloud/moment.
 * All functions work on local time like moment did, and the fixed format
 * helpers produce the exact same output as the moment format tokens they
 * replace so stored and exported values keep the same representation.
 */

/**
 * Current time as a unix timestamp in seconds.
 *
 * @return {number} unix timestamp in seconds
 */
export function nowUnix() {
	return Math.floor(Date.now() / 1000)
}

/**
 * Convert a date-ish value to a Date object.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {Date} the corresponding date
 */
export function parseDate(value) {
	if (value instanceof Date) {
		return value
	}
	return new Date(typeof value === 'number' ? value * 1000 : value)
}

/**
 * Parse a date-only 'YYYY-MM-DD' string as a local date (midnight local time).
 * `new Date(value)` alone would parse it as UTC midnight and shift the day in
 * some timezones.
 *
 * @param {string} value the 'YYYY-MM-DD' string to parse
 * @return {Date} the corresponding local date
 */
export function parseDateOnly(value) {
	const [year, month, day] = value.split('-').map((part) => parseInt(part, 10))
	return new Date(year, month - 1, day)
}

/**
 * Parse a 'YYYY-MM-DD[ HH:mm[:ss]]' string as a local date.
 * Non-ISO strings with a space separator are parsed as local time by browsers
 * but this is not specified, so parse the parts explicitly.
 *
 * @param {string} value the string to parse
 * @return {Date} the corresponding local date
 */
export function parseDateTimeString(value) {
	const [datePart, timePart] = value.trim().split(/\s+/)
	const date = parseDateOnly(datePart)
	if (timePart) {
		const [hour, minute, second] = timePart.split(':').map((part) => parseInt(part, 10))
		date.setHours(isNaN(hour) ? 0 : hour, isNaN(minute) ? 0 : minute, isNaN(second) ? 0 : second, 0)
	}
	return date
}

/**
 * Convert a date to a unix timestamp in seconds.
 *
 * @param {Date} date the date
 * @return {number} the unix timestamp in seconds
 */
export function dateToUnix(date) {
	return Math.floor(date.getTime() / 1000)
}

/**
 * Convert a date-ish value to a unix timestamp in seconds.
 * 'YYYY-MM-DD' and 'YYYY-MM-DD[ HH:mm[:ss]]' strings are parsed as local time,
 * like moment did.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {number} the unix timestamp in seconds
 */
export function toUnix(value) {
	if (typeof value === 'string') {
		const str = value.trim()
		if (/^\d{4}-\d{2}-\d{2}$/.test(str)) {
			return dateToUnix(parseDateOnly(str))
		}
		if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(str)) {
			return dateToUnix(parseDateTimeString(str))
		}
	}
	return dateToUnix(parseDate(value))
}

/**
 * Format a date as a local 'YYYY-MM-DD' string.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the 'YYYY-MM-DD' string
 */
export function formatDateIso(value) {
	const date = parseDate(value)
	const pad = (n) => String(n).padStart(2, '0')
	return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
}

/**
 * Format a date as a local 'HH:mm:ss' string.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @return {string} the 'HH:mm:ss' string
 */
export function formatTimeOfDay(value) {
	const date = parseDate(value)
	const pad = (n) => String(n).padStart(2, '0')
	return pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds())
}

/**
 * Local UTC offset of a date, as moment's 'Z' token ('+HH:mm').
 *
 * @param {Date} date the date
 * @return {string} the offset string
 */
function offsetString(date) {
	const offsetMinutes = -date.getTimezoneOffset()
	const sign = offsetMinutes >= 0 ? '+' : '-'
	const abs = Math.abs(offsetMinutes)
	return sign + String(Math.floor(abs / 60)).padStart(2, '0') + ':' + String(abs % 60).padStart(2, '0')
}

/**
 * Format a date as a local 'YYYY-MM-DD HH:mm:ss' string, optionally followed
 * by the local UTC offset like moment's 'Z' token ('+02:00'), with or without
 * surrounding parentheses.
 * Replaces the moment tokens 'YYYY-MM-DD HH:mm:ss', 'YYYY-MM-DD HH:mm:ss Z'
 * and 'YYYY-MM-DD HH:mm:ss (Z)'.
 *
 * @param {string|number|Date} value a date string, a unix timestamp (in seconds) or a Date
 * @param {boolean} withOffset append the local UTC offset
 * @param {boolean} offsetInParens wrap the offset in parentheses (implies withOffset)
 * @return {string} the formatted date
 */
export function formatDateTime(value, withOffset = false, offsetInParens = false) {
	let formatted = formatDateIso(value) + ' ' + formatTimeOfDay(value)
	if (withOffset || offsetInParens) {
		formatted += ' ' + (offsetInParens ? '(' + offsetString(parseDate(value)) + ')' : offsetString(parseDate(value)))
	}
	return formatted
}

/**
 * Shift a date-only 'YYYY-MM-DD' string by a number of days, as local dates.
 *
 * @param {string} isoDate the 'YYYY-MM-DD' string to shift
 * @param {number} days the number of days to add (can be negative)
 * @return {string} the shifted 'YYYY-MM-DD' string
 */
export function shiftIsoDate(isoDate, days) {
	const date = parseDateOnly(isoDate)
	date.setDate(date.getDate() + days)
	return formatDateIso(date)
}
