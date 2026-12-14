<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\PdoInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Preference\PdoUserPreferenceRepository;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Protocol\Atproto\PlcDirectoryClient;
use AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoPublisher;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Domain\Moderation\PdoModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\PdoPostRevisionRepository;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Http\Router;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\CurlHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Network\DnsHostResolver;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Platform\Storage\S3CompatibleClient;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\HttpActorResolver;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use AlohaSocial\Core\Security\SecretBox;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\Recommendation\DefaultRecommendationRanker;
use AlohaSocial\Core\Service\Recommendation\LiveRecommendationCandidates;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Core\Service\Recommendation\StoredRecommendationEligibility;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Server\Admin\AccountRoleAuthorization;
use AlohaSocial\Server\Admin\AllowListModerationActions;
use AlohaSocial\Server\Admin\DomainAllows;
use AlohaSocial\Server\Admin\MediaBlockHttpClient;
use AlohaSocial\Server\Admin\MediaBlocks;
use AlohaSocial\Server\Federation\Atproto\AtprotoBackoff;
use AlohaSocial\Server\Federation\Atproto\AtprotoReconciler;
use AlohaSocial\Server\Federation\Atproto\HandleVerifier;
use AlohaSocial\Server\Federation\Atproto\JetstreamEventSource;
use AlohaSocial\Server\Federation\ActivityPubRequestSigner;
use AlohaSocial\Server\Federation\Atproto\RemoteInteractionTargetPolicy;
use AlohaSocial\Server\Federation\BlueskyAccounts;
use AlohaSocial\Server\Federation\ModerationBlockedActorPolicy;
use AlohaSocial\Server\Federation\AtprotoOAuthService;
use AlohaSocial\Server\Federation\CompositeAtprotoAccounts;
use AlohaSocial\Server\Federation\CompositeAtprotoPublisher;
use AlohaSocial\Server\Federation\FederationHttpDiagnostics;
use AlohaSocial\Server\Federation\NativePdsAccountResolver;
use AlohaSocial\Server\Federation\NativePdsPublisher;
use AlohaSocial\Server\Federation\RemoteActorProfiles;
use AlohaSocial\Server\Federation\RemoteDirectory;
use AlohaSocial\Server\Federation\RemoteEngagement;
use AlohaSocial\Server\Federation\RemoteEngagementRefresher;
use AlohaSocial\Server\Federation\RemotePostImporter;
use AlohaSocial\Server\Federation\RemoteReactions;
use AlohaSocial\Server\Federation\RemoteReplies;
use AlohaSocial\Server\Federation\Mastodon\PdoEventBroker;
use AlohaSocial\Server\Federation\RemoteMentionResolver;
use AlohaSocial\Server\Accounts\AccountErasureCleanup;
use AlohaSocial\Server\Accounts\AccountDirectory;
use AlohaSocial\Server\Accounts\AccountProfileProvider;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Accounts\EmailChangeService;
use AlohaSocial\Server\Accounts\EmailVerificationService;
use AlohaSocial\Server\Accounts\Invitations;
use AlohaSocial\Server\Accounts\RegistrationService;
use AlohaSocial\Server\Admin\AdminService;
use AlohaSocial\Server\Auth\LoginThrottle;
use AlohaSocial\Server\Auth\MfaService;
use AlohaSocial\Server\Community\Announcements;
use AlohaSocial\Server\Community\Archives;
use AlohaSocial\Server\Community\AudiencePreferencePolicy;
use AlohaSocial\Server\Community\Collections;
use AlohaSocial\Server\Community\Drafts;
use AlohaSocial\Server\Community\Exports;
use AlohaSocial\Server\Community\FederatedStoryRepository;
use AlohaSocial\Server\Community\ImportJobs;
use AlohaSocial\Server\Community\Imports;
use AlohaSocial\Server\Community\FeaturedTags;
use AlohaSocial\Server\Community\FederatedTimeline;
use AlohaSocial\Server\Community\FeedInterests;
use AlohaSocial\Server\Community\FollowRequests;
use AlohaSocial\Server\Community\ForYouFeed;
use AlohaSocial\Server\Community\InstancePages;
use AlohaSocial\Server\Community\KokuaBoard;
use AlohaSocial\Server\Community\LiveUpdates;
use AlohaSocial\Server\Community\Memories;
use AlohaSocial\Server\Community\NotificationTypePolicyAdapter;
use AlohaSocial\Server\Community\PinnedPosts;
use AlohaSocial\Server\Community\Preferences;
use AlohaSocial\Server\Community\SocialGraph;
use AlohaSocial\Server\Community\StarterPacks;
use AlohaSocial\Server\Community\Stories;
use AlohaSocial\Server\Community\Trends;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\PasswordResetService;
use AlohaSocial\Server\Auth\SessionManager;
use AlohaSocial\Server\Auth\SessionRepository;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Db\InstrumentedConnection;
use AlohaSocial\Server\Db\PdoFactory;
use AlohaSocial\Server\Http\RateLimiter;
use AlohaSocial\Server\Http\View;
use AlohaSocial\Server\Push\NotificationPushSink;
use AlohaSocial\Server\Push\PushSender;
use AlohaSocial\Server\Push\PushService;
use AlohaSocial\Server\Recommendation\DiscoverableRecommendationEligibility;
use AlohaSocial\Server\Recommendation\ForYouAdapter;
use AlohaSocial\Server\Recommendation\PdoRecommendationSnapshotCache;
use AlohaSocial\Server\Recommendation\RecommendationConsent;
use AlohaSocial\Server\Recommendation\TopLevelPostCandidateSource;
use AlohaSocial\Server\Storage\StorageFactory;
use AlohaSocial\Server\Interactions\PostInteractions;
use AlohaSocial\Server\Interactions\AtprotoRemoteInteractions;
use AlohaSocial\Server\Mail\LogMailer;
use AlohaSocial\Server\Mail\MailOutbox;
use AlohaSocial\Server\Mail\SmtpMailer;
use AlohaSocial\Server\Migrations\CoreSchemaFingerprint;
use AlohaSocial\Server\Migrations\MigrationRunner;
use AlohaSocial\Server\Migrations\Migrations;
use AlohaSocial\Server\Migrations\SchemaNotReady;
use AlohaSocial\Server\Setup\FederationPreflight;
use AlohaSocial\Server\Setup\SetupService;
use AlohaSocial\Server\Support\Metrics;
use AlohaSocial\Server\Support\RuntimeLogger;
use AlohaSocial\Server\Support\SecretKeyFile;
use RuntimeException;
use Throwable;

/**
 * The boot sequence from the server blueprint, steps 1-9.
 *
 * Every step fails loudly: a half-working instance that serves 500s on the
 * first request is worse than one that refuses to start. The schema check
 * runs before anything queries a table, so a forgotten migration produces a
 * readable message instead of a PDO exception.
 */
final class ApplicationFactory
{
    public function __construct(
        private readonly HostConfig $config,
        private readonly string $root,
        private readonly ?HttpClient $httpClient = null,
        private readonly ?HostResolver $hostResolver = null,
        private readonly ?S3CompatibleClient $s3ClientOverride = null,
    ) {
    }

    public function boot(): Runtime
    {
        $clock = new SystemClock();
        $ids = new RandomIdGenerator();

        // 2. Database — every query is timed into the process Metrics so
        // /metrics can report request-path database latency and errors.
        $metrics = new Metrics();
        $database = new InstrumentedConnection(PdoFactory::connect($this->config), $metrics);
        $this->assertSchemaCurrent($database);

        // 4. Instance keys, sealed at rest. The persistent identity binds the
        // key, origin and database before any request can use stale actor ids.
        $signingKey = (new KeyStore($database, $this->secretBox(), $clock))->loadOrCreate();
        (new InstallationIdentity(
            $database,
            $this->config->varDirectory,
            $this->config->instanceUrl,
            $signingKey->publicKeyPem(),
            $clock,
        ))->assertCurrent();

        // 5. HTTP client and DNS policy (shared by federation, media, threads)
        $logger = new RuntimeLogger($database, $clock);
        $httpClient = $this->httpClient ?? new CurlHttpClient();
        if ($httpClient instanceof BoundedHttpClient) {
            // Delivery failures otherwise reach the queue as a bare status.
            $httpClient = new FederationHttpDiagnostics($httpClient, $logger);
            // The media block list refuses remote-media byte downloads from
            // listed hosts on every bounded fetch the core makes; it stays a
            // BoundedHttpClient so the core's media fetcher still wires up.
            $httpClient = new MediaBlockHttpClient($httpClient, new MediaBlocks($database));
        }
        $hostResolver = $this->hostResolver ?? new DnsHostResolver();
        // The host's federation allow list rides on the moderation-action
        // repository the core turns into its ModerationPolicy; core has no
        // separate allow-list port, so the decorator answers the policy's
        // domain question for it. The same instance guards remote fetches.
        $instanceHost = parse_url($this->config->instanceUrl, PHP_URL_HOST);
        $moderationActions = new AllowListModerationActions(
            new PdoModerationActionRepository($database),
            new DomainAllows($database),
            is_string($instanceHost) ? $instanceHost : null,
        );
        $moderationPolicy = new StoredModerationPolicy($moderationActions);
        $targetGuard = new FederationTargetGuard(
            $hostResolver,
            $moderationPolicy,
        );
        // Authorized-fetch peers refuse unsigned actor and object reads. One
        // local actor signs those GETs; every local actor shares the instance
        // key, so any existing account can author the request. The provider is
        // resolved per request: accounts may be created after this boot.
        $requestSigner = new ActivityPubRequestSigner(
            $signingKey,
            new ActivityFactory($this->config->coreConfig()),
            $clock,
            static function () use ($database): ?string {
                $id = $database->fetchValue(
                    'SELECT id FROM account WHERE disabled_at IS NULL ORDER BY created_at ASC, id ASC LIMIT 1',
                );

                return is_string($id) && trim($id) !== '' ? $id : null;
            },
        );
        $remoteDirectory = new RemoteDirectory(
            $httpClient,
            $targetGuard,
            $this->config->discoveryInstance,
            $requestSigner,
        );

        // 6.-8. Repositories, queue/log and the core assembly
        $accounts = new AccountRepository($database, $clock);
        $directory = new AccountDirectory($accounts);
        $queue = new PdoJobQueue($database, $clock, $ids);
        $activityLog = new PdoActivityLog($database);

        $storage = StorageFactory::create($this->config, $this->s3ClientOverride);
        $blobStore = $storage->blobStore;

        $blueskyAccounts = new BlueskyAccounts($database, $httpClient, $this->secretBox(), $clock, $targetGuard);
        $pdsRepository = new PdoPdsRepository($database);
        $pdsDirectory = $this->config->atprotoPds
            ? new PlcDirectoryClient($httpClient, $this->config->atprotoPlcUrl, 10, $targetGuard)
            : null;
        $nativePds = $this->config->atprotoPds
            ? new NativePdsService(
                $this->config->coreConfig(),
                $pdsRepository,
                $this->secretBox(),
                $clock,
                $blobStore,
                $pdsDirectory,
            )
            : null;
        $atprotoAccounts = $nativePds === null
            ? $blueskyAccounts
            : new CompositeAtprotoAccounts(
                new NativePdsAccountResolver($this->config, $pdsRepository, $database),
                $blueskyAccounts,
            );
        $externalAtprotoPublisher = new XrpcAtprotoPublisher($httpClient);
        $atprotoPublisher = $nativePds === null
            ? $externalAtprotoPublisher
            : new CompositeAtprotoPublisher(
                new NativePdsPublisher($nativePds, $pdsRepository),
                $externalAtprotoPublisher,
            );
        // The core recommendation row is the consent source of truth; this
        // object mirrors the legacy host opt-out flag onto it (and back) and
        // materializes the implicit-consent row the legacy feed implied.
        $recommendationConsent = new RecommendationConsent(
            $database,
            $clock,
            new PdoRecommendationRepository($database),
        );
        $preferences = new Preferences($database, $clock, $recommendationConsent);
        $featuredTags = new FeaturedTags($database, $clock);
        $socialGraph = new SocialGraph($database, $this->config->instanceUrl);
        $remoteActorProfiles = new RemoteActorProfiles($database, $remoteDirectory, $clock);

        // Inbound AT Protocol content arrives through a host-owned Jetstream
        // relay. The core keeps the durable store and the cursor; this object
        // only owns the WebSocket transport and the instance-side filter.
        $atprotoJetstream = $this->config->atprotoJetstreamUrl === ''
            ? null
            : new JetstreamEventSource($this->config->atprotoJetstreamUrl, $database, $clock);
        $atprotoBackoff = $atprotoJetstream === null
            ? null
            : new AtprotoBackoff($this->config->varDirectory . '/atproto-sync.json', $clock);
        $atprotoFollowRepository = new PdoAtprotoFollowRepository($database);
        $atprotoInboundRepository = new PdoAtprotoInboundRepository($database);
        $atprotoTargetPolicy = new RemoteInteractionTargetPolicy(
            $atprotoInboundRepository,
            new PdoBlockRepository($database),
            $atprotoJetstream?->name() ?? JetstreamEventSource::NAME,
        );
        $mastodonEventBroker = new PdoEventBroker($database, $clock);
        $remotePostImporter = new RemotePostImporter($database, $remoteDirectory, $clock);
        $pushSubscriptions = new PushService($database, $clock, $this->secretBox());

        $coreConfig = $this->config->coreConfig();
        // The host assembles the recommendation service itself — PDO
        // stores, the shared snapshot cache and the discoverability
        // decorator — and injects it into forHost(), whose assembly
        // otherwise falls back to a process-local snapshot cache that
        // cannot survive PHP-FPM. The seven core routes then serve it
        // through the normal kernel; no dispatch intercept is needed.
        //
        // Consent (unification step 2): the core
        // `social_recommendation_preference` row is authoritative for these
        // endpoints. `RecommendationConsent` mirrors the legacy
        // `account_preference.recommendations_opt_out` flag onto it on every
        // host preferences write and back onto the flag on every core
        // preferences write (see DispatchPipeline), so both surfaces agree.
        $recommendationService = new RecommendationService(
            config: $coreConfig,
            candidates: new TopLevelPostCandidateSource(
                new PdoRecommendationCandidateSource($database),
                $database,
            ),
            store: new PdoRecommendationRepository($database),
            eligibility: new DiscoverableRecommendationEligibility(
                new StoredRecommendationEligibility(
                    new PdoBlockRepository($database),
                    new PdoMuteRepository($database),
                    $moderationPolicy,
                    $clock,
                    new PdoHiddenDomainRepository($database),
                    new UserPreferenceService(
                        new PdoUserPreferenceRepository($database),
                        $coreConfig,
                        $clock,
                    ),
                    new AiContentService($coreConfig),
                ),
                $database,
            ),
            ranker: new DefaultRecommendationRanker(),
            clock: $clock,
            ids: $ids,
            snapshots: new PdoRecommendationSnapshotCache($database),
            refresher: new LiveRecommendationCandidates(
                new PdoPostRepository($database),
                new PdoRemotePostRepository($database),
                new RemotePostAccess(
                    new PdoFollowingRepository($database),
                    new PdoBlockRepository($database),
                    new PdoInboundBlockRepository($database),
                ),
            ),
        );

        $app = Application::forHost(
            config: $coreConfig,
            database: $database,
            httpClient: $httpClient,
            signingKey: $signingKey,
            localActors: $directory,
            discoverableAccounts: $directory,
            queue: $queue,
            activityLog: $activityLog,
            actorResolver: new HttpActorResolver($httpClient),
            actorInboxResolver: $remoteDirectory,
            remotePostImporter: $remotePostImporter,
            mentionResolver: new RemoteMentionResolver($remoteDirectory),
            clock: $clock,
            logger: $logger,
            debug: $this->config->debug,
            blobStore: $blobStore,
            hostResolver: $hostResolver,
            atprotoAccounts: $atprotoAccounts,
            atprotoPublisher: $atprotoPublisher,
            atprotoFollowRepository: $atprotoFollowRepository,
            atprotoInbound: $atprotoInboundRepository,
            atprotoRemoteTargetPolicy: $atprotoTargetPolicy,
            localProfiles: new AccountProfileProvider($accounts, $preferences),
            directMessagePolicy: new AudiencePreferencePolicy($preferences, $socialGraph, 'dm_policy'),
            quotePolicy: new AudiencePreferencePolicy($preferences, $socialGraph, 'default_quote_policy'),
            notificationTypePolicy: new NotificationTypePolicyAdapter($preferences),
            pdsRepository: $pdsRepository,
            pdsSecrets: $this->secretBox(),
            pdsDirectory: $pdsDirectory,
            atprotoEventSource: $atprotoJetstream,
            eventBroker: $mastodonEventBroker,
            notificationEventSink: new NotificationPushSink(
                $pushSubscriptions,
                $preferences,
                $this->config->instanceName,
            ),
            moderationActions: $moderationActions,
            blockedActors: new ModerationBlockedActorPolicy($moderationPolicy),
            adminAuthorization: new AccountRoleAuthorization($accounts),
            // postHoldPolicy deliberately unset: this host has no hold
            // ruleset and no held-queue surface, so the core default
            // (NoPostHolds) is the honest answer, not a missing effort.
            featuredTagRepository: $featuredTags,
            recommendationService: $recommendationService,
            // Media stories share social_story with the host text stories;
            // the decorator keeps the `host-story:` rows out of the core
            // feed while every write path stays on the PDO repository.
            storyRepository: new FederatedStoryRepository(new PdoStoryRepository($database)),
        );

        $mailer = $this->config->mailTransport === 'smtp'
            ? new SmtpMailer(
                (string) $this->config->smtpHost,
                $this->config->smtpPort,
                $this->config->smtpEncryption,
                $this->config->smtpUser,
                $this->config->smtpPassword,
                $this->config->mailFrom,
                allowPlaintextAuth: $this->config->smtpAllowPlaintextAuth,
            )
            : new LogMailer($this->config->mailLogDirectory, $this->config->mailFrom);

        $passwordHasher = new PasswordHasher();
        $mailOutbox = new MailOutbox($database, $mailer, $this->secretBox(), $clock);
        $emailVerification = new EmailVerificationService(
            $database,
            $accounts,
            $mailOutbox,
            $clock,
            $this->config->instanceUrl,
        );
        $invitations = new Invitations($database, $clock);
        $emailChange = new EmailChangeService(
            $database,
            $accounts,
            $passwordHasher,
            $mailOutbox,
            $clock,
            $this->config->instanceUrl,
        );
        $sessions = new SessionManager(new SessionRepository($database), $accounts, $this->config, $clock);
        $mfa = new MfaService($database, $accounts, $this->secretBox(), $this->config, $clock);
        $interactions = new PostInteractions(
            $app->posts,
            $database,
            $clock,
            $app->notifications ?? throw new RuntimeException('The core notification service is not available.'),
            $this->config->instanceUrl,
            $app->atprotoInteractions,
            $preferences,
        );

        $instancePages = new InstancePages($database, $clock);
        $imports = new Imports(
            $database,
            $clock,
            $preferences,
            $featuredTags,
            $app->blocks,
            $app->following,
            $app->followers,
            $app->posts,
            $queue,
            $accounts,
            $this->config,
            $remoteDirectory,
        );

        $adminRuntime = new AdminRuntime(
            service: new AdminService(
                $database,
                $clock,
                $accounts,
                $passwordHasher,
                $sessions,
                $app,
                $this->config,
                $storage->s3Client,
                $emailChange,
                $instancePages,
                $mailer,
                $invitations,
                $mailOutbox,
                $mfa,
            ),
            instancePages: $instancePages,
        );

        $recommendationRuntime = new RecommendationRuntime(
            service: $recommendationService,
            consent: $recommendationConsent,
            forYou: new ForYouAdapter(
                $database,
                $clock,
                $recommendationService,
                $recommendationConsent,
                new FeedInterests($database, $clock),
                new ForYouFeed($database, $clock),
            ),
        );

        $mailRuntime = new MailRuntime(
            mailer: $mailer,
            mailOutbox: $mailOutbox,
            pushSubscriptions: $pushSubscriptions,
            pushSender: new PushSender(
                $pushSubscriptions,
                $httpClient instanceof BoundedHttpClient ? $httpClient : new CurlHttpClient(),
                $targetGuard,
                $this->config->instanceUrl,
                (string) $this->config->contactEmail,
                $clock,
                $logger,
            ),
        );

        $accountsRuntime = new AccountsRuntime(
            accounts: $accounts,
            accountErasureCleanup: new AccountErasureCleanup(
                $database,
                new ActivityFactory($this->config->coreConfig()),
                $clock,
            ),
            directory: $directory,
            registration: new RegistrationService(
                $this->config,
                $accounts,
                $passwordHasher,
                $database,
                $emailVerification,
                $invitations,
            ),
            invitations: $invitations,
            emailVerification: $emailVerification,
            emailChange: $emailChange,
            sessions: $sessions,
            mfa: $mfa,
            throttle: new LoginThrottle($database, $clock),
            passwordHasher: $passwordHasher,
            passwordReset: new PasswordResetService(
                $database,
                $accounts,
                $passwordHasher,
                $mailOutbox,
                $clock,
                $this->config->instanceUrl,
                $emailChange,
            ),
        );

        $federationRuntime = new FederationRuntime(
            remoteDirectory: $remoteDirectory,
            remotePostAccess: new RemotePostAccess(
                new PdoFollowingRepository($database),
                new PdoBlockRepository($database),
                new PdoInboundBlockRepository($database),
            ),
            remoteEngagement: new RemoteEngagement($database, $clock),
            remoteEngagementRefresher: new RemoteEngagementRefresher(
                $database,
                new RemoteEngagement($database, $clock),
                $remoteDirectory,
                $clock,
            ),
            remoteReactions: new RemoteReactions(
                $database,
                $app->reactions,
                $remotePostImporter,
            ),
            remoteReplies: new RemoteReplies(
                $database,
                $app->posts,
                new ActivityFactory($this->config->coreConfig(), $app->media),
                $remoteDirectory,
                $app->reactions,
                $remotePostImporter,
            ),
            remoteActorProfiles: $remoteActorProfiles,
            federatedTimeline: new FederatedTimeline(
                $database,
                new RemoteEngagement($database, $clock),
                $app->media,
                $remoteActorProfiles,
            ),
            blueskyAccounts: $blueskyAccounts,
            preflight: new FederationPreflight(
                $this->config,
                $database,
                $httpClient,
                $clock,
                new MigrationRunner($database, $clock, Migrations::all()),
            ),
            atprotoOAuth: new AtprotoOAuthService($database, $httpClient, $this->secretBox(), $clock, $targetGuard, $blueskyAccounts, $this->config),
            pds: $app->pds,
            pdsRepository: $pdsRepository,
            atprotoReconciler: $atprotoJetstream === null
                ? null
                : new AtprotoReconciler($database, $clock, $atprotoJetstream->name()),
            atprotoBackoff: $atprotoBackoff,
            atprotoRemoteInteractions: $app->atprotoInteractions === null ? null : new AtprotoRemoteInteractions(
                $database,
                $atprotoInboundRepository,
                $app->atprotoInteractions,
                $atprotoTargetPolicy,
                $atprotoJetstream?->name() ?? JetstreamEventSource::NAME,
            ),
            atprotoHandleVerifier: new HandleVerifier($httpClient, $targetGuard),
        );

        $communityRuntime = new CommunityRuntime(
            announcements: new Announcements($database, $clock),
            featuredTags: $featuredTags,
            trends: new Trends(
                $database,
                $clock,
                new StoredModerationPolicy($moderationActions),
                $socialGraph,
            ),
            memories: new Memories($database, $clock),
            stories: new Stories($database, $clock, $socialGraph),
            collections: new Collections($database, $clock, $app->posts),
            starterPacks: new StarterPacks($database, $clock, $accounts, $remoteDirectory),
            drafts: new Drafts($database, $clock),
            archives: new Archives($database, $clock, $app->posts),
            preferences: $preferences,
            exports: new Exports($database, $clock, $preferences, $this->config),
            imports: $imports,
            importJobs: new ImportJobs($database, $clock, $imports, $accounts, $this->secretBox(), $this->config),
            followRequests: new FollowRequests(
                $database,
                $clock,
                $app->followers,
                new ActivityFactory($this->config->coreConfig()),
                $app->notifications ?? throw new RuntimeException('The core notification service is not available.'),
                $app->followRequests,
            ),
            pinnedPosts: new PinnedPosts(
                $database,
                $app->pins ?? throw new RuntimeException('The core pin service is not available.'),
            ),
            kokua: new KokuaBoard($database, $clock),
            liveUpdates: new LiveUpdates($database, $clock, $socialGraph),
        );

        return new Runtime(
            config: $this->config,
            database: $database,
            app: $app,
            router: new Router($app->routes),
            rateLimiter: new RateLimiter(
                $database,
                $clock,
                enabled: getenv('ALOHASOCIAL_DISABLE_RATE_LIMITS') !== '1',
            ),
            accountsAuth: $accountsRuntime,
            mail: $mailRuntime,
            view: new View($this->root . '/resources/views'),
            clock: $clock,
            interactions: $interactions,
            federation: $federationRuntime,
            community: $communityRuntime,
            recommendation: $recommendationRuntime,
            administration: $adminRuntime,
            postRevisions: new PdoPostRevisionRepository($database),
            metrics: $metrics,
            setup: new SetupService(
                $this->config,
                $database,
                $accounts,
                $passwordHasher,
                $clock,
            ),

        );
    }

    public function root(): string
    {
        return $this->root;
    }

    private function assertSchemaCurrent(\AlohaSocial\Core\Platform\Db\Connection $database): void
    {
        $migrations = Migrations::all();
        $runner = new MigrationRunner($database, new SystemClock(), $migrations);

        if (!$runner->isInstalled()) {
            throw new SchemaNotReady(
                SchemaNotReady::KIND_INSTALL,
                'The database schema is not installed. Run: php bin/update.php',
            );
        }

        // A new migration that nobody ran would otherwise surface as a 500 on
        // the first request that touches the missing table.
        $applied = $runner->applied();
        $pending = [];
        foreach ($migrations as $migration) {
            if (!isset($applied[$migration->version()])) {
                $pending[] = $migration->version();
            }
        }

        if ($pending !== []) {
            throw new SchemaNotReady(
                SchemaNotReady::KIND_PENDING,
                'Pending migrations: ' . implode(', ', $pending) . '. Run: php bin/update.php',
            );
        }

        // Drift (edited applied migration, or a database newer than this
        // code) must fail at boot with a clear message, not weeks later
        // inside the updater or as a stray 500.
        $drift = $runner->drift();
        if ($drift !== null) {
            throw new SchemaNotReady(SchemaNotReady::KIND_DRIFT, $drift);
        }

        try {
            CoreSchemaFingerprint::assertCurrent($database);
        } catch (RuntimeException $exception) {
            throw new SchemaNotReady(SchemaNotReady::KIND_FINGERPRINT, $exception->getMessage(), $exception);
        }
    }

    /**
     * The encryption key lives outside the database and the repository: an
     * environment value or a file next to the other runtime state.
     */
    private function secretBox(): SecretBox
    {
        if ($this->config->secretKey !== null) {
            return OpenSslSecretBox::fromBase64Key($this->config->secretKey);
        }

        $file = $this->config->secretKeyFile;
        $value = SecretKeyFile::readOrCreate($file);

        try {
            return OpenSslSecretBox::fromBase64Key(trim($value));
        } catch (Throwable $exception) {
            throw new RuntimeException('The secret key file is not a valid key: ' . $file, 0, $exception);
        }
    }

}
