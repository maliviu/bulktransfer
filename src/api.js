/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const config = { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } }
const url = (path) => generateOcsUrl('apps/bulktransfer/api/v1' + path)
const data = (response) => response.data.ocs.data

export const getStatus = async () => data(await axios.get(url('/status'), config))
export const listJobs = async (all = false) => data(await axios.get(url('/jobs'), { ...config, params: { all: all ? 1 : 0 } })).jobs
export const listActiveJobs = async () => data(await axios.get(url('/jobs'), { ...config, params: { active: 1 } })).jobs
export const createJobs = async (payload) => data(await axios.post(url('/jobs'), payload, config))
export const controlJob = async (id, action) => data(await axios.post(url(`/jobs/${id}/${action}`), {}, config))
export const setJobRate = async (id, rateLimit) => data(await axios.put(url(`/jobs/${id}/rate`), { rateLimit }, config))
export const deleteJob = async (id) => data(await axios.delete(url(`/jobs/${id}`), config))
export const listItems = async (id, status, limit = 100, offset = 0) => data(await axios.get(url(`/jobs/${id}/items`), { ...config, params: { status, limit, offset } })).items
export const getSettings = async () => data(await axios.get(url('/settings'), config))
export const saveSettings = async (settings) => data(await axios.put(url('/settings'), settings, config))

/**
 * The translated message sent by the server, or a fallback.
 *
 * @param {any} error axios error
 * @param {string} fallback message
 */
export function errorMessage(error, fallback) {
	return error?.response?.data?.ocs?.meta?.message || fallback
}
