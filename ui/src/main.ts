/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue';
import { createAlohaUi } from '@alohasocial/ui';
import '@alohasocial/ui/style.css';
import './style.css';
import './brand.css';
import './modern.css';
import './admin.css';
import './tokens.css';
import './design.css';
import './system.css';
import './aloha.css';
import App from './App.vue';
import { bridge, initialLocale } from './bridge';
import { setLocale } from './lib/i18n';
import { dialogFocus } from './lib/dialogFocus';

setLocale(initialLocale === '' ? null : initialLocale);

createApp(App)
	.directive('dialog-focus', dialogFocus)
	.use(createAlohaUi({ bridge }))
	.mount('#aloha-social');
