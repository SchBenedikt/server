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
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\CurlHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Network\DnsHostResolver;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Platform\Storage\S3CompatibleClient;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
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
use AlohaSocial\Core\Support\IdGenerator;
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
use AlohaSocial\Server\Federation\HostAtprotoModerationPolicy;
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

        $databaseStack = $this->bootDatabase();
        $signingKey = $this->bootIdentity($databaseStack->database, $clock);
        $httpStack = $this->bootHttp($databaseStack->database, $clock, $signingKey);
        $accountStack = $this->bootAccounts($databaseStack->database, $clock, $ids, $httpStack);
        $coreStack = $this->bootCore($databaseStack->database, $clock, $ids, $httpStack, $accountStack, $signingKey);
        $hostServices = $this->bootHostServices($databaseStack->database, $clock, $httpStack, $accountStack, $coreStack);
        $federationRuntime = $this->bootFederation($databaseStack->database, $clock, $httpStack, $accountStack, $coreStack);
        $communityRuntime = $this->bootCommunity($databaseStack->database, $clock, $httpStack, $accountStack, $coreStack, $hostServices);

        return new Runtime(
            config: $this->config,
            database: $databaseStack->database,
            app: $coreStack->app,
            router: new Router($coreStack->app->routes),
            rateLimiter: new RateLimiter(
                $databaseStack->database,
                $clock,
                enabled: getenv('ALOHASOCIAL_DISABLE_RATE_LIMITS') !== '1',
            ),
            accountsAuth: $hostServices->accountsRuntime,
            mail: $hostServices->mailRuntime,
            view: new View($this->root . '/resources/views'),
            clock: $clock,
            interactions: $hostServices->interactions,
            federation: $federationRuntime,
            community: $communityRuntime,
            recommendation: $hostServices->recommendationRuntime,
            administration: $hostServices->adminRuntime,
            postRevisions: new PdoPostRevisionRepository($databaseStack->database),
            metrics: $databaseStack->metrics,
            setup: new SetupService(
                $this->config,
                $databaseStack->database,
                $accountStack->accounts,
                $hostServices->passwordHasher,
                $clock,
            ),

        );
    }

    private function bootDatabase(): DatabaseStack
    {
        // 2. Database — every query is timed into the process Metrics so
        // /metrics can report request-path database latency and errors.
        $metrics = new Metrics();
        $database = new InstrumentedConnection(PdoFactory::connect($this->config), $metrics);
        $this->assertSchemaCurrent($database);

        return new DatabaseStack(
            database: $database,
            metrics: $metrics,
        );
    }

    private function bootIdentity(Connection $database, Clock $clock): RsaKeyPair
    {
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

        return $signingKey;
    }

    private function bootHttp(Connection $database, Clock $clock, RsaKeyPair $signingKey): HttpStack
    {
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

        return new HttpStack(
            logger: $logger,
            httpClient: $httpClient,
            hostResolver: $hostResolver,
            targetGuard: $targetGuard,
            remoteDirectory: $remoteDirectory,
            moderationActions: $moderationActions,
            moderationPolicy: $moderationPolicy,
        );
    }

    private function bootAccounts(Connection $database, Clock $clock, IdGenerator $ids, HttpStack $httpStack): AccountStack
    {
        // 6.-8. Repositories, queue/log and the core assembly
        $accounts = new AccountRepository($database, $clock);
        $directory = new AccountDirectory($accounts);
        $queue = new PdoJobQueue($database, $clock, $ids);
        $activityLog = new PdoActivityLog($database);

        $storage = StorageFactory::create($this->config, $this->s3ClientOverride);
        $blobStore = $storage->blobStore;

        $blueskyAccounts = new BlueskyAccounts($database, $httpStack->httpClient, $this->secretBox(), $clock, $httpStack->targetGuard);
        $pdsRepository = new PdoPdsRepository($database);
        $pdsDirectory = $this->config->atprotoPds
            ? new PlcDirectoryClient($httpStack->httpClient, $this->config->atprotoPlcUrl, 10, $httpStack->targetGuard)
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
        $externalAtprotoPublisher = new XrpcAtprotoPublisher($httpStack->httpClient, null, $httpStack->targetGuard);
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
        $remoteActorProfiles = new RemoteActorProfiles($database, $httpStack->remoteDirectory, $clock);

        // Inbound AT Protocol content arrives through a host-owned Jetstream
        // relay. The core keeps the durable store and the cursor; this object
        // only owns the WebSocket transport and the instance-side filter.
        $atprotoJetstream = $this->config->atprotoJetstreamUrl === ''
            ? null
            : new JetstreamEventSource($this->config->atprotoJetstreamUrl, $database, $clock);
        $atprotoBackoff = $atprotoJetstream === null
            ? null
            : new AtprotoBackoff($this->config->varDirectory . '/atproto-sync.json', $clock);
        $atprotoReconcileBackoff = $atprotoJetstream === null
            ? null
            : new AtprotoBackoff($this->config->varDirectory . '/atproto-reconcile.json', $clock);
        $atprotoFollowRepository = new PdoAtprotoFollowRepository($database);
        $atprotoInboundRepository = new PdoAtprotoInboundRepository($database);
        $atprotoTargetPolicy = new RemoteInteractionTargetPolicy(
            $atprotoInboundRepository,
            new PdoBlockRepository($database),
            $atprotoJetstream?->name() ?? JetstreamEventSource::NAME,
        );
        $mastodonEventBroker = new PdoEventBroker($database, $clock);
        $remotePostImporter = new RemotePostImporter($database, $httpStack->remoteDirectory, $clock);
        $pushSubscriptions = new PushService($database, $clock, $this->secretBox());

        return new AccountStack(
            accounts: $accounts,
            directory: $directory,
            queue: $queue,
            activityLog: $activityLog,
            storage: $storage,
            blobStore: $blobStore,
            blueskyAccounts: $blueskyAccounts,
            pdsRepository: $pdsRepository,
            pdsDirectory: $pdsDirectory,
            nativePds: $nativePds,
            atprotoAccounts: $atprotoAccounts,
            atprotoPublisher: $atprotoPublisher,
            recommendationConsent: $recommendationConsent,
            preferences: $preferences,
            featuredTags: $featuredTags,
            socialGraph: $socialGraph,
            remoteActorProfiles: $remoteActorProfiles,
            atprotoJetstream: $atprotoJetstream,
            atprotoBackoff: $atprotoBackoff,
            atprotoReconcileBackoff: $atprotoReconcileBackoff,
            atprotoFollowRepository: $atprotoFollowRepository,
            atprotoInboundRepository: $atprotoInboundRepository,
            atprotoTargetPolicy: $atprotoTargetPolicy,
            mastodonEventBroker: $mastodonEventBroker,
            remotePostImporter: $remotePostImporter,
            pushSubscriptions: $pushSubscriptions,
        );
    }

    private function bootCore(Connection $database, Clock $clock, IdGenerator $ids, HttpStack $httpStack, AccountStack $accountStack, RsaKeyPair $signingKey): CoreStack
    {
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
                    $httpStack->moderationPolicy,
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
            httpClient: $httpStack->httpClient,
            signingKey: $signingKey,
            localActors: $accountStack->directory,
            discoverableAccounts: $accountStack->directory,
            queue: $accountStack->queue,
            activityLog: $accountStack->activityLog,
            actorResolver: new HttpActorResolver($httpStack->httpClient),
            actorInboxResolver: $httpStack->remoteDirectory,
            remotePostImporter: $accountStack->remotePostImporter,
            mentionResolver: new RemoteMentionResolver($httpStack->remoteDirectory),
            clock: $clock,
            logger: $httpStack->logger,
            debug: $this->config->debug,
            blobStore: $accountStack->blobStore,
            hostResolver: $httpStack->hostResolver,
            atprotoAccounts: $accountStack->atprotoAccounts,
            atprotoPublisher: $accountStack->atprotoPublisher,
            atprotoFollowRepository: $accountStack->atprotoFollowRepository,
            atprotoInbound: $accountStack->atprotoInboundRepository,
            atprotoRemoteTargetPolicy: $accountStack->atprotoTargetPolicy,
            atprotoModeration: new HostAtprotoModerationPolicy($httpStack->moderationPolicy),
            localProfiles: new AccountProfileProvider($accountStack->accounts, $accountStack->preferences),
            directMessagePolicy: new AudiencePreferencePolicy($accountStack->preferences, $accountStack->socialGraph, 'dm_policy'),
            quotePolicy: new AudiencePreferencePolicy($accountStack->preferences, $accountStack->socialGraph, 'default_quote_policy'),
            notificationTypePolicy: new NotificationTypePolicyAdapter($accountStack->preferences),
            pdsRepository: $accountStack->pdsRepository,
            pdsSecrets: $this->secretBox(),
            pdsDirectory: $accountStack->pdsDirectory,
            atprotoEventSource: $accountStack->atprotoJetstream,
            eventBroker: $accountStack->mastodonEventBroker,
            notificationEventSink: new NotificationPushSink(
                $accountStack->pushSubscriptions,
                $accountStack->preferences,
                $this->config->instanceName,
            ),
            moderationActions: $httpStack->moderationActions,
            blockedActors: new ModerationBlockedActorPolicy($httpStack->moderationPolicy),
            adminAuthorization: new AccountRoleAuthorization($accountStack->accounts),
            // postHoldPolicy deliberately unset: this host has no hold
            // ruleset and no held-queue surface, so the core default
            // (NoPostHolds) is the honest answer, not a missing effort.
            featuredTagRepository: $accountStack->featuredTags,
            recommendationService: $recommendationService,
            // Media stories share social_story with the host text stories;
            // the decorator keeps the `host-story:` rows out of the core
            // feed while every write path stays on the PDO repository.
            storyRepository: new FederatedStoryRepository(new PdoStoryRepository($database)),
        );

        return new CoreStack(
            app: $app,
            recommendationService: $recommendationService,
            coreConfig: $coreConfig,
        );
    }

    private function bootHostServices(Connection $database, Clock $clock, HttpStack $httpStack, AccountStack $accountStack, CoreStack $coreStack): HostServicesStack
    {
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
            $accountStack->accounts,
            $mailOutbox,
            $clock,
            $this->config->instanceUrl,
        );
        $invitations = new Invitations($database, $clock);
        $emailChange = new EmailChangeService(
            $database,
            $accountStack->accounts,
            $passwordHasher,
            $mailOutbox,
            $clock,
            $this->config->instanceUrl,
        );
        $sessions = new SessionManager(new SessionRepository($database), $accountStack->accounts, $this->config, $clock);
        $mfa = new MfaService($database, $accountStack->accounts, $this->secretBox(), $this->config, $clock, $passwordHasher);
        $interactions = new PostInteractions(
            $coreStack->app->posts,
            $database,
            $clock,
            $coreStack->app->notifications ?? throw new RuntimeException('The core notification service is not available.'),
            $this->config->instanceUrl,
            $coreStack->app->atprotoInteractions,
            $accountStack->preferences,
        );

        $instancePages = new InstancePages($database, $clock);
        $imports = new Imports(
            $database,
            $clock,
            $accountStack->preferences,
            $accountStack->featuredTags,
            $coreStack->app->blocks,
            $coreStack->app->following,
            $coreStack->app->followers,
            $coreStack->app->posts,
            $accountStack->queue,
            $accountStack->accounts,
            $this->config,
            $httpStack->remoteDirectory,
        );

        $adminRuntime = new AdminRuntime(
            service: new AdminService(
                $database,
                $clock,
                $accountStack->accounts,
                $passwordHasher,
                $sessions,
                $coreStack->app,
                $this->config,
                $accountStack->storage->s3Client,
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
            service: $coreStack->recommendationService,
            consent: $accountStack->recommendationConsent,
            forYou: new ForYouAdapter(
                $database,
                $clock,
                $coreStack->recommendationService,
                $accountStack->recommendationConsent,
                new FeedInterests($database, $clock),
                new ForYouFeed($database, $clock),
            ),
        );

        $mailRuntime = new MailRuntime(
            mailer: $mailer,
            mailOutbox: $mailOutbox,
            pushSubscriptions: $accountStack->pushSubscriptions,
            pushSender: new PushSender(
                $accountStack->pushSubscriptions,
                $httpStack->httpClient instanceof BoundedHttpClient ? $httpStack->httpClient : new CurlHttpClient(),
                $httpStack->targetGuard,
                $this->config->instanceUrl,
                (string) $this->config->contactEmail,
                $clock,
                $httpStack->logger,
            ),
        );

        $accountsRuntime = new AccountsRuntime(
            accounts: $accountStack->accounts,
            accountErasureCleanup: new AccountErasureCleanup(
                $database,
                new ActivityFactory($this->config->coreConfig()),
                $clock,
            ),
            directory: $accountStack->directory,
            registration: new RegistrationService(
                $this->config,
                $accountStack->accounts,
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
                $accountStack->accounts,
                $passwordHasher,
                $mailOutbox,
                $clock,
                $this->config->instanceUrl,
                $emailChange,
            ),
        );

        return new HostServicesStack(
            mailer: $mailer,
            passwordHasher: $passwordHasher,
            mailOutbox: $mailOutbox,
            emailVerification: $emailVerification,
            invitations: $invitations,
            emailChange: $emailChange,
            sessions: $sessions,
            mfa: $mfa,
            interactions: $interactions,
            instancePages: $instancePages,
            imports: $imports,
            adminRuntime: $adminRuntime,
            recommendationRuntime: $recommendationRuntime,
            mailRuntime: $mailRuntime,
            accountsRuntime: $accountsRuntime,
        );
    }

    private function bootFederation(Connection $database, Clock $clock, HttpStack $httpStack, AccountStack $accountStack, CoreStack $coreStack): FederationRuntime
    {
        $federationRuntime = new FederationRuntime(
            remoteDirectory: $httpStack->remoteDirectory,
            remotePostAccess: new RemotePostAccess(
                new PdoFollowingRepository($database),
                new PdoBlockRepository($database),
                new PdoInboundBlockRepository($database),
            ),
            remoteEngagement: new RemoteEngagement($database, $clock),
            remoteEngagementRefresher: new RemoteEngagementRefresher(
                $database,
                new RemoteEngagement($database, $clock),
                $httpStack->remoteDirectory,
                $clock,
            ),
            remoteReactions: new RemoteReactions(
                $database,
                $coreStack->app->reactions,
                $accountStack->remotePostImporter,
            ),
            remoteReplies: new RemoteReplies(
                $database,
                $coreStack->app->posts,
                new ActivityFactory($this->config->coreConfig(), $coreStack->app->media),
                $httpStack->remoteDirectory,
                $coreStack->app->reactions,
                $accountStack->remotePostImporter,
            ),
            remoteActorProfiles: $accountStack->remoteActorProfiles,
            federatedTimeline: new FederatedTimeline(
                $database,
                new RemoteEngagement($database, $clock),
                $coreStack->app->media,
                $accountStack->remoteActorProfiles,
            ),
            blueskyAccounts: $accountStack->blueskyAccounts,
            preflight: new FederationPreflight(
                $this->config,
                $database,
                $httpStack->httpClient,
                $clock,
                new MigrationRunner($database, $clock, Migrations::all()),
            ),
            atprotoOAuth: new AtprotoOAuthService($database, $httpStack->httpClient, $this->secretBox(), $clock, $httpStack->targetGuard, $accountStack->blueskyAccounts, $this->config),
            pds: $coreStack->app->pds,
            pdsRepository: $accountStack->pdsRepository,
            atprotoReconciler: $accountStack->atprotoJetstream === null
                ? null
                : new AtprotoReconciler($database, $clock, $accountStack->atprotoJetstream->name()),
            atprotoBackoff: $accountStack->atprotoBackoff,
            atprotoReconcileBackoff: $accountStack->atprotoReconcileBackoff,
            atprotoRemoteInteractions: $coreStack->app->atprotoInteractions === null ? null : new AtprotoRemoteInteractions(
                $database,
                $accountStack->atprotoInboundRepository,
                $coreStack->app->atprotoInteractions,
                $accountStack->atprotoTargetPolicy,
                $accountStack->atprotoJetstream?->name() ?? JetstreamEventSource::NAME,
            ),
            atprotoHandleVerifier: new HandleVerifier($httpStack->httpClient, $httpStack->targetGuard, null, $clock),
        );

        return $federationRuntime;
    }

    private function bootCommunity(Connection $database, Clock $clock, HttpStack $httpStack, AccountStack $accountStack, CoreStack $coreStack, HostServicesStack $hostServices): CommunityRuntime
    {
        $communityRuntime = new CommunityRuntime(
            announcements: new Announcements($database, $clock),
            featuredTags: $accountStack->featuredTags,
            trends: new Trends(
                $database,
                $clock,
                new StoredModerationPolicy($httpStack->moderationActions),
                $accountStack->socialGraph,
            ),
            memories: new Memories($database, $clock),
            stories: new Stories($database, $clock, $accountStack->socialGraph),
            collections: new Collections($database, $clock, $coreStack->app->posts),
            starterPacks: new StarterPacks($database, $clock, $accountStack->accounts, $httpStack->remoteDirectory),
            drafts: new Drafts($database, $clock),
            archives: new Archives($database, $clock, $coreStack->app->posts),
            preferences: $accountStack->preferences,
            exports: new Exports($database, $clock, $accountStack->preferences, $this->config),
            imports: $hostServices->imports,
            importJobs: new ImportJobs($database, $clock, $hostServices->imports, $accountStack->accounts, $this->secretBox(), $this->config),
            followRequests: new FollowRequests(
                $database,
                $clock,
                $coreStack->app->followers,
                new ActivityFactory($this->config->coreConfig()),
                $coreStack->app->notifications ?? throw new RuntimeException('The core notification service is not available.'),
                $coreStack->app->followRequests,
            ),
            pinnedPosts: new PinnedPosts(
                $database,
                $coreStack->app->pins ?? throw new RuntimeException('The core pin service is not available.'),
            ),
            kokua: new KokuaBoard($database, $clock),
            liveUpdates: new LiveUpdates($database, $clock, $accountStack->socialGraph),
        );

        return $communityRuntime;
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
