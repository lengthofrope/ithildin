<?php

use App\Http\Controllers\Account\DataController;
use App\Http\Controllers\Account\RecoveryCodeController;
use App\Http\Controllers\Account\SecurityController;
use App\Http\Controllers\Account\TotpController;
use App\Http\Controllers\Account\TrustedDeviceController;
use App\Http\Controllers\Account\WebAuthnCredentialController;
use App\Http\Controllers\Admin\EnrichmentController;
use App\Http\Controllers\Admin\EnrichmentSettingsController;
use App\Http\Controllers\Admin\GraphConsoleController;
use App\Http\Controllers\Admin\InvitationController as AdminInvitationController;
use App\Http\Controllers\Admin\MemberController;
use App\Http\Controllers\Admin\ModelSettingsController;
use App\Http\Controllers\Admin\OntologyController;
use App\Http\Controllers\Admin\MergeCandidateController;
use App\Http\Controllers\Admin\ProviderController;
use App\Http\Controllers\Admin\ProviderModelController;
use App\Http\Controllers\Admin\RealmController;
use App\Http\Controllers\Admin\RealmLinkController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AskController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Auth\FactorSetupController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RecoveryCodeVerificationController;
use App\Http\Controllers\Auth\SecondStepController;
use App\Http\Controllers\Auth\TotpSetupController;
use App\Http\Controllers\Auth\TotpVerificationController;
use App\Http\Controllers\Auth\WebAuthnSetupController;
use App\Http\Controllers\Auth\WebAuthnVerificationController;
use App\Http\Controllers\DefaultRealmController;
use App\Http\Controllers\Explore\ExploreController;
use App\Http\Controllers\Graph\FactController;
use App\Http\Controllers\Graph\FactCorrectionController;
use App\Http\Controllers\Graph\FactHidingController;
use App\Http\Controllers\Graph\NodeMergeController;
use App\Http\Controllers\Graph\NodeSearchController;
use App\Http\Controllers\Graph\PeopleController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\Graph\PersonController;
use App\Http\Controllers\Graph\PersonPageController;
use App\Http\Controllers\Graph\RelationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Imports\ImportBatchController;
use App\Http\Controllers\Imports\ImportController;
use App\Http\Controllers\Imports\ImportPresetController;
use App\Http\Controllers\Imports\MappingSuggestionController;
use App\Http\Controllers\Imports\ImportProgressController;
use App\Http\Controllers\Imports\ImportProposalController;
use App\Http\Controllers\Imports\ImportReviewController;
use App\Http\Controllers\Imports\ImportUndoController;
use App\Http\Controllers\Imports\WordImportController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\Notes\NoteController;
use App\Http\Controllers\Notes\NoteListController;
use App\Http\Controllers\Notes\NoteShowController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\Pwa\ManifestController;
use App\Http\Controllers\Pwa\ServiceWorkerController;
use App\Http\Controllers\RealmSwitchController;
use App\Http\Controllers\Review\ExtractionController;
use App\Http\Controllers\Review\ItemDecisionController;
use App\Http\Controllers\Review\ReviewController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'show'])->middleware('auth')->name('home');
Route::get('/menu', [MenuController::class, 'show'])->middleware('auth')->name('menu');
Route::view('/offline', 'offline')->name('offline');
Route::get('/manifest.webmanifest', [ManifestController::class, 'show'])->name('pwa.manifest');
Route::get('/sw.js', [ServiceWorkerController::class, 'show'])->name('pwa.service-worker');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/login/verify', [SecondStepController::class, 'create'])->name('login.verify');
    Route::post('/login/verify/totp', [TotpVerificationController::class, 'store'])->name('login.verify.totp');
    Route::post('/login/verify/recovery-code', [RecoveryCodeVerificationController::class, 'store'])->name('login.verify.recovery-code');
    Route::post('/login/verify/webauthn/options', [WebAuthnVerificationController::class, 'options'])->name('login.verify.webauthn.options');
    Route::post('/login/verify/webauthn', [WebAuthnVerificationController::class, 'store'])->name('login.verify.webauthn');
    Route::get('/login/setup', [FactorSetupController::class, 'create'])->name('login.setup');
    Route::post('/login/setup/totp', [TotpSetupController::class, 'store'])->name('login.setup.totp');
    Route::post('/login/setup/totp/confirm', [TotpSetupController::class, 'confirm'])->name('login.setup.totp.confirm');
    Route::post('/login/setup/webauthn/options', [WebAuthnSetupController::class, 'options'])->name('login.setup.webauthn.options');
    Route::post('/login/setup/webauthn', [WebAuthnSetupController::class, 'store'])->name('login.setup.webauthn');
});

Route::post('/notes', [NoteController::class, 'store'])->middleware('auth')->name('notes.store');
Route::get('/notes', [NoteListController::class, 'index'])->middleware('auth')->name('notes.index');
Route::get('/notes/{note}', [NoteShowController::class, 'show'])->whereUuid('note')->middleware('auth')->name('notes.show');

Route::get('/ask', [AskController::class, 'show'])->middleware('auth')->name('ask.show');
Route::post('/ask', [AskController::class, 'store'])->middleware('auth')->name('ask.store');
Route::delete('/ask', [AskController::class, 'clear'])->middleware('auth')->name('ask.clear');
Route::get('/search', [SearchController::class, 'show'])->middleware('auth')->name('search');
Route::get('/discovery', [DiscoveryController::class, 'show'])->middleware('auth')->name('discovery');

Route::middleware('auth')->prefix('explore')->name('explore.')->group(function () {
    Route::get('/', [ExploreController::class, 'show'])->name('show');
    Route::get('/overview', [ExploreController::class, 'overview'])->name('overview');
    Route::get('/search', [ExploreController::class, 'search'])->name('search');
    Route::get('/neighbourhood/{node}', [ExploreController::class, 'neighbourhood'])->where('node', '[A-Za-z0-9_.:-]+')->name('neighbourhood');
});

Route::middleware('auth')->prefix('graph')->name('graph.')->group(function () {
    Route::get('/people', [PeopleController::class, 'index'])->name('people');
    Route::post('/people', [PersonController::class, 'store'])->name('people.store');
    Route::get('/people/{node}', [PersonPageController::class, 'show'])->where('node', '[A-Za-z0-9_.:-]+')->name('people.show');
    Route::get('/nodes', [NodeSearchController::class, 'index'])->name('nodes');
    Route::post('/nodes/{node}/merge', [NodeMergeController::class, 'store'])->where('node', '[A-Za-z0-9_.:-]+')->name('nodes.merge');
    Route::post('/relations', [RelationController::class, 'store'])->name('relations.store');
    Route::post('/facts', [FactController::class, 'store'])->name('facts.store');
    Route::get('/facts/{edge}/correct', [FactCorrectionController::class, 'create'])->where('edge', '[A-Za-z0-9_.:-]+')->name('facts.correct');
    Route::post('/facts/{edge}/correct', [FactCorrectionController::class, 'store'])->where('edge', '[A-Za-z0-9_.:-]+')->name('facts.correct.store');
    Route::post('/facts/{edge}/hide', [FactHidingController::class, 'store'])->where('edge', '[A-Za-z0-9_.:-]+')->name('facts.hide');
    Route::delete('/facts/{edge}/hide', [FactHidingController::class, 'destroy'])->where('edge', '[A-Za-z0-9_.:-]+')->name('facts.unhide');
});

Route::middleware('auth')->prefix('imports')->name('imports.')->group(function () {
    Route::get('/', [ImportController::class, 'index'])->name('index');
    Route::post('/', [ImportController::class, 'store'])->name('store');
    Route::get('/word', [WordImportController::class, 'index'])->name('word.index');
    Route::post('/word', [WordImportController::class, 'store'])->name('word.store');
    Route::get('/word/{batch}', [WordImportController::class, 'show'])->whereNumber('batch')->name('word.show');
    Route::get('/word/{batch}/undo', [WordImportController::class, 'confirmUndo'])->whereNumber('batch')->name('word.undo.confirm');
    Route::delete('/word/{batch}/undo', [WordImportController::class, 'destroy'])->whereNumber('batch')->name('word.undo.destroy');
    Route::get('/{batch}', [ImportBatchController::class, 'show'])->whereNumber('batch')->name('show');
    Route::post('/{batch}/proposals', [ImportProposalController::class, 'store'])->whereNumber('batch')->name('proposals.store');
    Route::post('/{batch}/suggestion', [MappingSuggestionController::class, 'store'])->whereNumber('batch')->name('suggestion.store');
    Route::get('/{batch}/progress', [ImportProgressController::class, 'show'])->whereNumber('batch')->name('progress');
    Route::get('/{batch}/review', [ImportReviewController::class, 'show'])->whereNumber('batch')->name('review');
    Route::post('/{batch}/decisions', [ImportReviewController::class, 'decide'])->whereNumber('batch')->name('decisions.store');
    Route::post('/{batch}/approval', [ImportReviewController::class, 'approve'])->whereNumber('batch')->name('approval.store');
    Route::get('/{batch}/undo', [ImportUndoController::class, 'confirm'])->whereNumber('batch')->name('undo.confirm');
    Route::delete('/{batch}/undo', [ImportUndoController::class, 'destroy'])->whereNumber('batch')->name('undo.destroy');
    Route::post('/{batch}/presets', [ImportPresetController::class, 'store'])->whereNumber('batch')->name('presets.store');
    Route::post('/{batch}/preset', [ImportPresetController::class, 'apply'])->whereNumber('batch')->name('presets.apply');
});

Route::middleware('auth')->prefix('review')->name('review.')->group(function () {
    Route::get('/', [ReviewController::class, 'index'])->name('index');
    Route::get('/{extraction}', [ExtractionController::class, 'show'])->whereNumber('extraction')->name('show');
    Route::post('/{extraction}/approve-all', [ExtractionController::class, 'approveAll'])->whereNumber('extraction')->name('approve-all');
    Route::post('/{extraction}/items/{item}/approve', [ItemDecisionController::class, 'approve'])->whereNumber(['extraction', 'item'])->scopeBindings()->name('items.approve');
    Route::post('/{extraction}/items/{item}/edit', [ItemDecisionController::class, 'edit'])->whereNumber(['extraction', 'item'])->scopeBindings()->name('items.edit');
    Route::post('/{extraction}/items/{item}/link', [ItemDecisionController::class, 'link'])->whereNumber(['extraction', 'item'])->scopeBindings()->name('items.link');
    Route::post('/{extraction}/items/{item}/reject', [ItemDecisionController::class, 'reject'])->whereNumber(['extraction', 'item'])->scopeBindings()->name('items.reject');
    Route::post('/{extraction}/requeue', [ReviewController::class, 'requeue'])->whereNumber('extraction')->name('requeue');
});

Route::post('/realm', [RealmSwitchController::class, 'store'])->middleware('auth')->name('realm.switch');
Route::put('/realm/default', [DefaultRealmController::class, 'update'])->middleware('auth')->name('realm.default');

Route::middleware('auth')->prefix('admin/realms')->name('admin.realms.')->group(function () {
    Route::get('/', [RealmController::class, 'index'])->name('index');
    Route::post('/', [RealmController::class, 'store'])->name('store');
    Route::patch('/{realm}', [RealmController::class, 'update'])->whereNumber('realm')->name('update');
});

Route::middleware('auth')->prefix('admin/merge-candidates')->name('admin.merge-candidates.')->group(function () {
    Route::get('/', [MergeCandidateController::class, 'index'])->name('index');
    Route::post('/{candidate}/merge', [MergeCandidateController::class, 'merge'])->whereNumber('candidate')->name('merge');
    Route::post('/{candidate}/dismiss', [MergeCandidateController::class, 'dismiss'])->whereNumber('candidate')->name('dismiss');
});

Route::middleware('auth')->prefix('admin/realm-links')->name('admin.realm-links.')->group(function () {
    Route::get('/', [RealmLinkController::class, 'index'])->name('index');
    Route::post('/', [RealmLinkController::class, 'store'])->name('store');
    Route::post('/{link}/propose', [RealmLinkController::class, 'propose'])->whereNumber('link')->name('propose');
    Route::get('/{link}/unlink', [RealmLinkController::class, 'confirmUnlink'])->whereNumber('link')->name('confirm-unlink');
    Route::delete('/{link}', [RealmLinkController::class, 'destroy'])->whereNumber('link')->name('destroy');
    Route::post('/proposals/{proposal}/approve', [RealmLinkController::class, 'approve'])->whereNumber('proposal')->name('approve');
    Route::post('/proposals/{proposal}/reject', [RealmLinkController::class, 'reject'])->whereNumber('proposal')->name('reject');
});

Route::middleware('auth')->prefix('admin/providers')->name('admin.providers.')->group(function () {
    Route::get('/', [ProviderController::class, 'index'])->name('index');
    Route::get('/create', [ProviderController::class, 'create'])->name('create');
    Route::post('/', [ProviderController::class, 'store'])->name('store');
    Route::get('/{provider}/edit', [ProviderController::class, 'edit'])->whereNumber('provider')->name('edit');
    Route::patch('/{provider}', [ProviderController::class, 'update'])->whereNumber('provider')->name('update');
    Route::delete('/{provider}', [ProviderController::class, 'destroy'])->whereNumber('provider')->name('destroy');
    Route::post('/{provider}/enable', [ProviderController::class, 'enable'])->whereNumber('provider')->name('enable');
    Route::post('/{provider}/disable', [ProviderController::class, 'disable'])->whereNumber('provider')->name('disable');
    Route::post('/{provider}/test', [ProviderController::class, 'test'])->whereNumber('provider')->name('test');
    Route::post('/{provider}/models', [ProviderModelController::class, 'store'])->whereNumber('provider')->name('models.store');
    Route::patch('/{provider}/models/{model}', [ProviderModelController::class, 'update'])->whereNumber(['provider', 'model'])->scopeBindings()->name('models.update');
    Route::delete('/{provider}/models/{model}', [ProviderModelController::class, 'destroy'])->whereNumber(['provider', 'model'])->scopeBindings()->name('models.destroy');
});

Route::middleware('auth')->prefix('admin/models')->name('admin.models.')->group(function () {
    Route::get('/', [ModelSettingsController::class, 'show'])->name('show');
    Route::patch('/roles/{role}', [ModelSettingsController::class, 'updateRole'])->name('update-role');
    Route::patch('/realms/{realm}/local-only', [ModelSettingsController::class, 'updateLocalOnly'])->whereNumber('realm')->name('local-only');
    Route::post('/tokens-per-second', [ModelSettingsController::class, 'measure'])->name('measure');
    Route::post('/switches/{switch}/retry', [ModelSettingsController::class, 'retrySwitch'])->whereNumber('switch')->name('retry-switch');
});

Route::middleware('auth')->prefix('admin/enrichment/settings')->name('admin.enrichment.settings.')->group(function () {
    Route::patch('/', [EnrichmentSettingsController::class, 'update'])->name('update');
    Route::patch('/sources/{source}', [EnrichmentSettingsController::class, 'updateSource'])->name('source');
});

Route::middleware('auth')->prefix('admin/enrichment')->name('admin.enrichment.')->group(function () {
    Route::get('/', [EnrichmentController::class, 'index'])->name('index');
    Route::post('/{enrichment}/retry', [EnrichmentController::class, 'retry'])->whereNumber('enrichment')->name('retry');
    Route::post('/{enrichment}/reenrich', [EnrichmentController::class, 'reenrich'])->whereNumber('enrichment')->name('reenrich');
    Route::get('/{enrichment}/remove', [EnrichmentController::class, 'confirmRemove'])->whereNumber('enrichment')->name('confirm-remove');
    Route::delete('/{enrichment}', [EnrichmentController::class, 'destroy'])->whereNumber('enrichment')->name('destroy');
});

Route::middleware('auth')->prefix('admin/graph')->name('admin.graph.')->group(function () {
    Route::get('/', [GraphConsoleController::class, 'show'])->name('show');
    Route::post('/', [GraphConsoleController::class, 'run'])->name('run');
});

Route::middleware('auth')->prefix('admin/ontology')->name('admin.ontology.')->group(function () {
    Route::get('/', [OntologyController::class, 'index'])->name('index');
    Route::post('/{proposal}/approve', [OntologyController::class, 'approve'])->whereNumber('proposal')->name('approve');
    Route::post('/{proposal}/reject', [OntologyController::class, 'reject'])->whereNumber('proposal')->name('reject');
});

Route::middleware('auth')->prefix('admin/users')->name('admin.users.')->group(function () {
    Route::get('/', [UserController::class, 'index'])->name('index');
    Route::post('/members', [MemberController::class, 'store'])->name('members.store');
    Route::patch('/members/{member}', [MemberController::class, 'update'])->whereNumber('member')->name('members.update');
    Route::get('/members/{member}/remove', [MemberController::class, 'confirmRemoval'])->whereNumber('member')->name('members.confirm-removal');
    Route::delete('/members/{member}', [MemberController::class, 'destroy'])->whereNumber('member')->name('members.destroy');
    Route::post('/members/{member}/invitation', [AdminInvitationController::class, 'storeForSubject'])->whereNumber('member')->name('members.invite');
    Route::post('/invitations', [AdminInvitationController::class, 'store'])->name('invitations.store');
    Route::delete('/invitations/{invitation}', [AdminInvitationController::class, 'destroy'])->whereNumber('invitation')->name('invitations.destroy');
});

Route::middleware('throttle:20,1')->prefix('invitations')->name('invitations.')->group(function () {
    Route::get('/{token}', [InvitationController::class, 'show'])->name('show');
    Route::post('/{token}', [InvitationController::class, 'store'])->name('store');
});

Route::post('/logout', [LogoutController::class, 'destroy'])->name('logout');

Route::middleware('auth')->get('/account/data', [DataController::class, 'show'])->name('account.data.show');

Route::middleware('auth')->prefix('account/security')->name('account.')->group(function () {
    Route::get('/', [SecurityController::class, 'show'])->name('security.show');
    Route::get('/totp', [TotpController::class, 'show'])->name('totp.show');
    Route::post('/totp', [TotpController::class, 'store'])->name('totp.store');
    Route::post('/totp/confirm', [TotpController::class, 'confirm'])->name('totp.confirm');
    Route::get('/recovery-codes', [RecoveryCodeController::class, 'show'])->name('recovery-codes.show');
    Route::post('/recovery-codes', [RecoveryCodeController::class, 'store'])->name('recovery-codes.store');
    Route::post('/webauthn/options', [WebAuthnCredentialController::class, 'options'])->name('webauthn.options');
    Route::post('/webauthn', [WebAuthnCredentialController::class, 'store'])->name('webauthn.store');
    Route::delete('/webauthn/{credential}', [WebAuthnCredentialController::class, 'destroy'])->whereNumber('credential')->name('webauthn.destroy');
    Route::delete('/trusted-devices', [TrustedDeviceController::class, 'destroy'])->name('trusted-devices.destroy');
});
