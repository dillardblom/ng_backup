<!--
  - SPDX-FileCopyrightText: 2026 Dillard Blom
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('ng_backup', 'Support')"
		:description="t('ng_backup', 'NG Backup is and stays free and open source (AGPL), for everyone. There are no paid-only features: without a contract you have, and keep, exactly the same app. Support is optional.')">
		<div class="ngb-support">
			<section>
				<h3>{{ t('ng_backup', 'Support contract') }}</h3>
				<p>{{ t('ng_backup', 'For organisations that rely on their backups: a fast, personal answer when it matters, during a restore. Ensembia, the developer of NG Backup, offers support contracts with response times, help with your installation and priority for your issues. With Nextcloud Enterprise, you can also get support through Nextcloud.') }}</p>
				<NcButton variant="primary" :href="supportUrl" target="_blank" rel="noopener noreferrer">
					{{ t('ng_backup', 'Support plans and prices ↗') }}
				</NcButton>
			</section>
			<section>
				<h3>{{ t('ng_backup', 'Without a contract') }}</h3>
				<p>{{ t('ng_backup', 'Bugs in NG Backup are fixed for everyone, with or without a contract. Report a bug or ask a question on GitHub.') }}</p>
				<a :href="repoUrl + '/issues'" target="_blank" rel="noopener noreferrer">{{ t('ng_backup', 'Issues on GitHub ↗') }}</a>
			</section>
			<section>
				<h3>{{ t('ng_backup', 'Like NG Backup?') }}</h3>
				<p>{{ t('ng_backup', 'A star on GitHub or a rating in the Nextcloud App Store helps others find it.') }}</p>
				<p class="ngb-support-links">
					<a :href="repoUrl" target="_blank" rel="noopener noreferrer">{{ t('ng_backup', 'Star on GitHub ↗') }}</a>
					<a href="https://apps.nextcloud.com/apps/ng_backup" target="_blank" rel="noopener noreferrer">{{ t('ng_backup', 'Rate in the App Store ↗') }}</a>
				</p>
			</section>
		</div>
	</NcSettingsSection>
</template>

<script setup>
import { getLanguage, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'

const repoUrl = 'https://github.com/dillardblom/ng_backup'
// The page on the Ensembia site, in Dutch for a Dutch Nextcloud, else in English
const supportUrl = 'https://www.ensembia.com/' + (getLanguage().startsWith('nl') ? 'nl' : 'en') + '/ng-backup/'
</script>

<style scoped>
.ngb-support section { margin: 0 0 24px; max-width: 760px; }
.ngb-support h3 { font-size: 1.15em; font-weight: bold; margin: 0 0 6px; }
.ngb-support p { margin: 0 0 10px; }
.ngb-support a:not(.button-vue) { color: var(--color-primary-element); text-decoration: underline; }
.ngb-support-links { display: flex; gap: 20px; flex-wrap: wrap; }
</style>
