<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

/**
 * The ordered migration list.
 *
 * Adding a migration means adding a class and appending it here; never edit an
 * applied migration, the runner rejects a changed checksum.
 */
final class Migrations
{
    /**
     * @return list<Migration>
     */
    public static function all(): array
    {
        return [
            new Version202611140001CoreSchema(),
            new Version202611140002HostSchema(),
            new Version202611140003RateLimitSchema(),
            new Version202611140004PasswordResetSchema(),
            new Version202611140005CoreMainSchema(),
            new Version202611150001AdminSchema(),
            new Version202611160001CommunitySchema(),
            new Version202611160002EngagementSchema(),
            new Version202611160003PreferencesSchema(),
            new Version202611160004FollowRequestSchema(),
            new Version202611160005AtprotoAccountSchema(),
            new Version202611160006PinnedPostSchema(),
            new Version202611160007CoreUpdateSchema(),
            new Version202611170001KokuaSchema(),
            new Version202611170002RuntimeErrorSchema(),
            new Version202611180001CoreSchemaFingerprint(),
            new Version202611180002RemoteReplySchema(),
            new Version202611180003AtprotoSessionSchema(),
            new Version202611180004StorySeenSchema(),
            new Version202611230001AtprotoFollowSchema(),
            new Version202611230002InboundBlocks(),
            new Version202611230003RemotePostReplyEdge(),
            new Version202611240001AtprotoInteractionPreferences(),
            new Version202611240002AtprotoPublicationPdsUrl(),
            new Version202611240003AtprotoInteractionLedger(),
            new Version202611240004AtprotoOAuthSchema(),
            new Version202611250001AtprotoPublicationCid(),
            new Version202611250002PostLanguage(),
            new Version202611250003MastodonOAuthSchema(),
            new Version202611260001AtprotoPublicationIdentity(),
            new Version202611260002RecommendationSnapshots(),
            new Version202611270001AtprotoInteractionAccount(),
            new Version202611280001MastodonStreamEvents(),
            new Version202611280002ConversationMarkers(),
            new Version202611280003RecommendationImpressions(),
            new Version202611280004RemoteEngagementCache(),
            new Version202611280005RemoteActorProfileCache(),
            new Version202611280006RemoteReplyTargetWidth(),
            new Version202611280007ConsolidatePinsAndArchive(),
            new Version202611280008ConsolidateCollectionsAndStories(),
            new Version202611280009RepairStoryViews(),
            new Version202611280010StarterPacks(),
            new Version202611280011RepairDirectMessageRoots(),
            new Version202611280012RemotePostAudience(),
            new Version202611280013RemoteAudienceFingerprint(),
            new Version202611280014CredentialVersioning(),
            new Version202611280015InstallationIdentity(),
            new Version202611280016LocalPostRemoteReplyEdge(),
            new Version202611280017RemotePollAudience(),
            new Version202611280018ScheduledPostPoll(),
            new Version202611280019StreamEventNotificationId(),
            new Version202611280020MailOutbox(),
            new Version202611280021EmailVerification(),
            new Version202611280022EmailChange(),
            new Version202611280023SchemaMigrationProvenance(),
            new Version202611280024JobLastError(),
            new Version202611280025Mfa(),
            new Version202611280026AtprotoRemoteAudience(),
            new Version202611280027RemoteEngagementRequest(),
            new Version202611280028OnboardingDismissal(),
            new Version202611280029ReportAssignment(),
            new Version202611280030InstancePages(),
            new Version202611280031PushSubscriptions(),
            new Version202611280032PushDelivery(),
            new Version202611280033ModerationPublicComment(),
            new Version202611280034DraftLanguage(),
            new Version202611280035AccountInvitations(),
            new Version202611280036DismissedAnnouncements(),
            new Version202611280037CoreSchemaFingerprintRefresh(),
            new Version202611280038RecommendationOptOut(),
            new Version202611280039RemoteObjectTombstones(),
            new Version202611280040ActivityLogDigest(),
            new Version202611280041UiLocale(),
            new Version202611280042PostDeliveries(),
            new Version202611280043AccountDisabledReason(),
            new Version202611280044UiDensity(),
            new Version202611280045StreamEventStatusId(),
            new Version202611290001FeedMarkers(),
            new Version202611290002ShowReplies(),
            new Version202611290003PendingUpdateAudience(),
            new Version202611290004HiddenDomainHides(),
            new Version202611290005FeedPreferences(),
            new Version202611290006CoreSchemaColumns(),
            new Version202611290007LinkCards(),
            new Version202611290008GroupedConversations(),
            new Version202611290009ModerationAllowAndAppeals(),
            new Version202611290010AccountImportJobs(),
            new Version202611290011CoreSchemaTables(),
            new Version202611290012CoreSchemaColumns(),
            new Version202611300001CoreRecommendationSnapshots(),
            new Version202611300002CoreRecommendationConsent(),
            new Version202611300003ModerationMediaBlocks(),
            new Version202612010001TotpReplayGuard(),
            new Version202612010002ImportJobSingleActive(),
            new Version202612140001PdsBlobReferences(),
            new Version202612140002MfaRecoveryCodeHashWidth(),
            new Version202612150001JobSubjectRef(),
            new Version202612150002AtprotoOAuthFlowUniqueness(),
            new Version202612150003PublicationUriIndex(),
        ];
    }
}
