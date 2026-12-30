<?php

namespace App\Providers;

use App\Access\Application\Ports\ActivationStore;
use App\Access\Application\Ports\ManageGroupsStore;
use App\Access\Application\Ports\PermissionStore;
use App\Access\Application\Ports\RoleGrants;
use App\Access\Application\Ports\SuperuserAccounts;
use App\Access\Infrastructure\EloquentSuperusers;
use App\Access\Infrastructure\LaravelActivationStore;
use App\Access\Infrastructure\LaravelManageGroups;
use App\Access\Infrastructure\SpatiePermissions;
use App\Access\Infrastructure\SpatieRoleGrants;
use App\Generation\Application\Ports\JsonGenerator;
use App\Generation\Infrastructure\GeminiGenerator;
use App\Invitations\Application\Ports as Invitations;
use App\Invitations\Application\Ports\DiagnosticMail;
use App\Invitations\Application\Ports\InstitutionAccounts;
use App\Invitations\Infrastructure as InvitationAdapters;
use App\Invitations\Infrastructure\ResendDiagnosticMail;
use App\Invitations\Infrastructure\SqlInstitutionAccounts;
use App\Library\Application\MaterialRepository;
use App\Library\Application\Ports\ManageMaterialsStore;
use App\Library\Infrastructure\LaravelManageMaterials;
use App\Library\Infrastructure\LaravelMaterialRepository;
use App\Oral\Application\Ports\AgentProvisioner;
use App\Oral\Application\Ports\ExamStore;
use App\Oral\Application\Ports\OralStore;
use App\Oral\Application\Ports\PendingResults;
use App\Oral\Application\Ports\VisionGateway;
use App\Oral\Application\Ports\VoiceGateway;
use App\Oral\Infrastructure\AgentVoiceGateway;
use App\Oral\Infrastructure\HttpAgentProvisioner;
use App\Oral\Infrastructure\HttpVisionGateway;
use App\Oral\Infrastructure\LaravelOralStore;
use App\Oral\Infrastructure\SqlExamStore;
use App\Oral\Infrastructure\SqlPendingResults;
use App\Practice\Application\IdentityLookup;
use App\Practice\Application\Ports\LinkStore;
use App\Practice\Application\Ports\ManageLinksStore;
use App\Practice\Application\Ports\ManageStudentGroupsStore;
use App\Practice\Application\Ports\PracticeCatalogFactory;
use App\Practice\Application\PracticeStore;
use App\Practice\Infrastructure\EcuadorIdentityLookup;
use App\Practice\Infrastructure\LaravelCatalogFactory;
use App\Practice\Infrastructure\LaravelManageLinks;
use App\Practice\Infrastructure\LaravelManageStudentGroups;
use App\Practice\Infrastructure\LaravelPracticeStore;
use App\Practice\Infrastructure\SqlLinks;
use App\Proctoring\Application\Ports as Proctoring;
use App\Proctoring\Domain\StrikePolicy;
use App\Proctoring\Infrastructure as ProctoringAdapters;
use App\Questions\Application\Ports as Questions;
use App\Questions\Application\Ports\QuestionImages;
use App\Questions\Infrastructure as QuestionAdapters;
use App\Questions\Infrastructure\LocalQuestionImages;
use App\Roster\Application\Ports as Roster;
use App\Roster\Infrastructure as RosterAdapters;
use App\Services\Practices;
use App\Services\QuestionnaireDocxExporter;
use App\Study\Application\Ports\BrowsePlansStore;
use App\Study\Application\Ports\DocumentRenderer;
use App\Study\Application\Ports\PlanningAgent;
use App\Study\Application\Ports\PlanStore;
use App\Study\Application\Ports\StudyImages;
use App\Study\Infrastructure\EloquentPlanStore;
use App\Study\Infrastructure\LangGraphPlanner;
use App\Study\Infrastructure\LaravelBrowsePlans;
use App\Study\Infrastructure\LocalStudyImages;
use App\Study\Infrastructure\OfficeRenderer;
use App\Teaching\Application\Ports\BrowseWorkspaceStore;
use App\Teaching\Application\Ports\ExamMailer;
use App\Teaching\Application\Ports\InvitationLinks;
use App\Teaching\Application\Ports\ListExamsStore;
use App\Teaching\Application\Ports\QuestionnaireWord;
use App\Teaching\Application\Ports\ReportPdf;
use App\Teaching\Application\Ports\ReportStore;
use App\Teaching\Application\Ports\TeachingStore;
use App\Teaching\Infrastructure\DompdfReports;
use App\Teaching\Infrastructure\LaravelBrowseWorkspace;
use App\Teaching\Infrastructure\LaravelInvitationLinks;
use App\Teaching\Infrastructure\LaravelListExams;
use App\Teaching\Infrastructure\ResendExamMailer;
use App\Teaching\Infrastructure\SqlReportStore;
use App\Teaching\Infrastructure\SqlTeachingStore;
use App\Usage\Application\Ports\InspectUsageStore;
use App\Usage\Application\Ports\UsageRecorder;
use App\Usage\Application\Ports\UsageStore;
use App\Usage\Application\RecordUsage;
use App\Usage\Infrastructure\LaravelInspectUsage;
use App\Usage\Infrastructure\SqlUsageStore;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Resend\Client;

class AppServiceProvider extends ServiceProvider
{
    public $bindings = [
        RoleGrants::class => SpatieRoleGrants::class,
        ActivationStore::class => LaravelActivationStore::class,
        ManageStudentGroupsStore::class => LaravelManageStudentGroups::class,
        ManageGroupsStore::class => LaravelManageGroups::class,
        BrowseWorkspaceStore::class => LaravelBrowseWorkspace::class,
        ManageMaterialsStore::class => LaravelManageMaterials::class,
        InspectUsageStore::class => LaravelInspectUsage::class,
        BrowsePlansStore::class => LaravelBrowsePlans::class,
        ManageLinksStore::class => LaravelManageLinks::class,
        ListExamsStore::class => LaravelListExams::class,
        InvitationLinks::class => LaravelInvitationLinks::class,
        QuestionnaireWord::class => QuestionnaireDocxExporter::class,
        DiagnosticMail::class => ResendDiagnosticMail::class,
        PendingResults::class => SqlPendingResults::class,
        AgentProvisioner::class => HttpAgentProvisioner::class,
        SuperuserAccounts::class => EloquentSuperusers::class,
        PracticeCatalogFactory::class => LaravelCatalogFactory::class,
        InstitutionAccounts::class => SqlInstitutionAccounts::class,
        ExamMailer::class => ResendExamMailer::class,
        ReportPdf::class => DompdfReports::class,
        ReportStore::class => SqlReportStore::class,
        TeachingStore::class => SqlTeachingStore::class,
        ExamStore::class => SqlExamStore::class,
        LinkStore::class => SqlLinks::class,
        PermissionStore::class => SpatiePermissions::class,
        DocumentRenderer::class => OfficeRenderer::class,
        StudyImages::class => LocalStudyImages::class,
        QuestionImages::class => LocalQuestionImages::class,
        UsageRecorder::class => RecordUsage::class,
        JsonGenerator::class => GeminiGenerator::class,
        UsageStore::class => SqlUsageStore::class,
        Invitations\AccountStore::class => InvitationAdapters\EloquentAccountStore::class,
        Invitations\InvitationSender::class => InvitationAdapters\ResendInvitationSender::class,
        Proctoring\IncidentStore::class => ProctoringAdapters\SqlIncidentStore::class,
        Proctoring\IncidentCache::class => ProctoringAdapters\LaravelIncidentCache::class,
        Questions\GenerationNotifier::class => QuestionAdapters\BroadcastGenerationNotifier::class,
        Questions\QuestionOutbox::class => QuestionAdapters\SqlQuestionOutbox::class,
        Questions\GenerationQueue::class => QuestionAdapters\DatabaseGenerationQueue::class,
        Questions\QuestionStore::class => QuestionAdapters\SqlQuestionStore::class,
        Roster\RosterStore::class => RosterAdapters\SqlRosterStore::class,
        Roster\SpreadsheetReader::class => RosterAdapters\XlsxReader::class,
        Roster\PdfReader::class => RosterAdapters\GeminiPdfReader::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Study\Application\Ports\StudyDispatch::class, \App\Study\Infrastructure\StudyOutbox::class);
        $this->app->bind(StrikePolicy::class, fn () => new StrikePolicy(max(1, (int) config('exam.max_strikes', 3))));
        $this->app->bind(Questions\QuestionGenerator::class, fn ($app) => $app->make(
            filled(config('exam.internal_token')) ? QuestionAdapters\LangGraphQuestions::class : QuestionAdapters\GeminiQuestions::class
        ));
        $this->app->bind(VoiceGateway::class, AgentVoiceGateway::class);
        $this->app->bind(OralStore::class, LaravelOralStore::class);
        $this->app->bind(VisionGateway::class, HttpVisionGateway::class);
        $this->app->bind(PlanStore::class, EloquentPlanStore::class);
        $this->app->bind(PlanningAgent::class, LangGraphPlanner::class);
        $this->app->bind(PracticeStore::class, LaravelPracticeStore::class);
        $this->app->bind(IdentityLookup::class, EcuadorIdentityLookup::class);
        $this->app->bind(MaterialRepository::class, fn () => new LaravelMaterialRepository(new Practices(auth()->user())));
        $this->app->bind(Client::class, fn () => \Resend::client(config('services.resend.key')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('oral', fn (Request $request) => [
            Limit::perMinute(2400)->by('ip:'.$request->ip()),
            Limit::perMinute(120)->by('attempt:'.hash('sha256', $request->route('token') ?? '')),
        ]);
    }
}
