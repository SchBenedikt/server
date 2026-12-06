/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { type Ref, type ShallowRef } from 'vue';
import type { UiFailure } from '../api-error.js';
import type { UiCapabilityManifest, UiCapabilityViewer } from '../types.js';
export interface CapabilitiesState {
    /** The manifest, or null while loading, after a failure, or on an old core. */
    readonly manifest: Ref<UiCapabilityManifest | null>;
    readonly viewer: Ref<UiCapabilityViewer | null>;
    readonly loading: Ref<boolean>;
    readonly error: ShallowRef<UiFailure | null>;
    /**
     * Whether a feature may be offered. An unknown manifest (loading, failed
     * fetch, core without the endpoint) stays permissive so a component never
     * hides a working action; a loaded manifest is authoritative.
     */
    isEnabled(feature: string): boolean;
    /** The manifest's reason code for a disabled feature, else null. */
    reason(feature: string): string | null;
    /** Re-fetch the manifest; the explicit invalidation after config changes. */
    reload(): Promise<void>;
}
/**
 * Loads the core capability manifest once per bridge and shares it between
 * components. `reload()` re-fetches after the host signals a configuration
 * or role change; until then the cached report is reused.
 */
export declare function useCapabilities(): CapabilitiesState;
