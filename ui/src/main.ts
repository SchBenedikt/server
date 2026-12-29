/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue';
import { createAlohaUi } from '@alohasocial/ui';
import '@alohasocial/ui/style.css';
/*
 * Stylesheet layering, in cascade order. aloha.css is the final app-wide
 * visual layer and the single palette source; guest.css finishes the public
 * landing layout. tokens.css carries spacing, type, motion, focus and
 * layer tokens.
 * The older layers (style/brand/modern/admin/design/system) still own
 * layout and component rules aloha.css does not restate, so they are
 * retired component by component — a rule moves only with its deletion
 * from the older file, never by layering a competing copy on top. The
 * css-tokens test guards the palette split and the total CSS budget.
 */
import './style.css';
import './brand.css';
import './modern.css';
import './admin.css';
import './tokens.css';
import './design.css';
import './system.css';
import './aloha.css';
import './guest.css';
import App from './App.vue';
import { bridge, initialLocale } from './bridge';
import { setLocale } from './lib/i18n';
import { dialogFocus } from './lib/dialogFocus';

setLocale(initialLocale === '' ? null : initialLocale);

createApp(App)
	.directive('dialog-focus', dialogFocus)
	.use(createAlohaUi({ bridge }))
	.mount('#aloha-social');
