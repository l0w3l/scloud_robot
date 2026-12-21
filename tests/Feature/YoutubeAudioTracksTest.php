<?php

use App\Data\YtDlp\Youtube\YoutubeVideoData;
use App\Models\YoutubeVideo;
use App\Models\YoutubeVideoFormat;
use App\Services\Telegram\TelegramService;
use App\Services\YtDlp\YtDlpServiceFactory;
use App\Telegram\Handlers\Inline\SearchTracksHandler;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons\ChooseYoutubeAudioButton;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons\UploadChosenFormatButton;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\ChoseFormatInlineKeyboardFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Lowel\Telepath\Helpers\Hasher;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\Update\Update;

uses(RefreshDatabase::class);

function multiAudioYoutubeFixture(): array
{
    return [
        'id' => 'wrFsapf0Enk',
        'title' => 'Multi audio video',
        'language' => 'fr',
        'formats' => [
            ['format_id' => '251-0', 'resolution' => 'audio only', 'language' => 'es', 'language_preference' => -1, 'format_note' => 'Spanish, medium', 'vcodec' => 'none', 'acodec' => 'opus', 'filesize' => 140_000],
            ['format_id' => '251-1', 'resolution' => 'audio only', 'language' => 'en', 'language_preference' => 5, 'format_note' => 'English (default), medium', 'vcodec' => 'none', 'acodec' => 'opus', 'filesize' => 130_000],
            ['format_id' => '251-2', 'resolution' => 'audio only', 'language' => 'fr', 'language_preference' => 10, 'format_note' => 'French original, medium', 'vcodec' => 'none', 'acodec' => 'opus', 'filesize' => 120_000],
            ['format_id' => '251-drc', 'resolution' => 'audio only', 'language' => 'fr', 'language_preference' => 10, 'format_note' => 'French original, medium, DRC', 'vcodec' => 'none', 'acodec' => 'opus', 'filesize' => 125_000],
            ['format_id' => '137', 'width' => 1920, 'height' => 1080, 'resolution' => '1920x1080', 'vcodec' => 'avc1', 'acodec' => 'none', 'filesize' => 1_000_000],
            ['format_id' => '136', 'width' => 1280, 'height' => 720, 'resolution' => '1280x720', 'vcodec' => 'avc1', 'acodec' => 'none', 'filesize' => 500_000],
            ['format_id' => '18', 'width' => 640, 'height' => 360, 'resolution' => '640x360', 'vcodec' => 'avc1', 'acodec' => 'mp4a', 'filesize' => 100_000],
        ],
    ];
}

function collectMultiAudioMetadata(): YoutubeVideoData
{
    Process::fake(['*' => Process::result(output: json_encode(multiAudioYoutubeFixture()))]);
    $service = new TelegramService(app(YtDlpServiceFactory::class));

    return $service->collectYoutubeMetadata('wrFsapf0Enk');
}

it('selects the original audio track first and creates a variant for every available language', function () {
    $data = collectMultiAudioMetadata();
    $formats = collect($data->formats);

    expect($formats->pluck('format_id')->all())->toBe([
        '136+251-2',
        '137+251-2',
        '251-2',
        '136+251-1',
        '137+251-1',
        '251-1',
        '136+251-0',
        '137+251-0',
        '251-0',
    ]);

    $original = $formats->firstWhere('format_id', '136+251-2');
    expect($original)->not->toBeNull()
        ->and($original->audio_language)->toBe('fr')
        ->and($original->audio_label)->toBe('French')
        ->and($original->audio_is_original)->toBeTrue()
        ->and($original->filesize)->toBe(620_000);

    expect($formats->firstWhere('format_id', '136+251-0'))
        ->not->toBeNull()
        ->and($formats->firstWhere('format_id', '136+251-0')->audio_is_original)->toBeFalse()
        ->and($formats->firstWhere('format_id', '136+251-0')->audio_label)->toBe('Spanish');

    $audioOnly = $formats->where('resolution', 'audio only')->values();
    expect($audioOnly)->toHaveCount(3)
        ->and($audioOnly->pluck('format_id')->all())->toBe(['251-2', '251-1', '251-0'])
        ->and($audioOnly->first()->audio_is_original)->toBeTrue();
});

it('keeps single audio format selectors unchanged', function () {
    Process::fake(['*' => Process::result(output: json_encode([
        'id' => 'singleaudio',
        'title' => 'Single audio',
        'formats' => [
            ['format_id' => '140', 'resolution' => 'audio only', 'language' => 'en', 'vcodec' => 'none', 'acodec' => 'mp4a', 'filesize' => 500_000],
            ['format_id' => '137', 'width' => 1920, 'height' => 1080, 'resolution' => '1920x1080', 'vcodec' => 'avc1', 'acodec' => 'none', 'filesize' => 20_000_000],
        ],
    ]))]);

    $data = (new TelegramService(app(YtDlpServiceFactory::class)))->collectYoutubeMetadata('singleaudio');
    $formats = collect($data->formats);

    expect($formats->pluck('format_id')->all())->toBe(['137+140', '140'])
        ->and($formats->first()->filesize)->toBe(20_500_000)
        ->and($formats->first()->audio_is_original)->toBeTrue();
});

it('refreshes legacy cached metadata and preserves matching file ids', function () {
    $data = collectMultiAudioMetadata();
    $video = YoutubeVideo::create([
        'youtube_id' => 'wrFsapf0Enk',
        'title' => 'Old title',
        'metadata_version' => 1,
    ]);
    $video->formats()->create([
        'format_id' => '136+251-0',
        'resolution' => '1280x720',
        'filesize' => 640_000,
        'file_id' => 'cached-spanish',
    ]);
    $stale = $video->formats()->create([
        'format_id' => 'stale-format',
        'resolution' => '640x360',
        'file_id' => 'stale-file',
    ]);

    $service = new TelegramService(app(YtDlpServiceFactory::class));
    expect($service->resolveYoutubeLink('https://youtu.be/wrFsapf0Enk'))->toBe('wrFsapf0Enk');

    $refreshed = YoutubeVideo::createFor($data);
    expect($refreshed->metadata_version)->toBe(YoutubeVideo::METADATA_VERSION)
        ->and($refreshed->title)->toBe('Multi audio video')
        ->and(YoutubeVideoFormat::whereKey($stale->id)->exists())->toBeFalse();

    $formats = $refreshed->formats()->get();
    expect($formats->first()->format_id)->toBe('136+251-2')
        ->and($formats->pluck('format_id')->all())->toContain('136+251-2', '136+251-0')
        ->and($formats->firstWhere('format_id', '136+251-0')->file_id)->toBe('cached-spanish');

    expect($service->resolveYoutubeLink('https://youtu.be/wrFsapf0Enk'))
        ->toBeInstanceOf(YoutubeVideo::class);
});

it('shows original audio formats in chat and exposes the language selector', function () {
    $data = collectMultiAudioMetadata();
    $video = YoutubeVideo::createFor($data);

    $keyboard = (new ChoseFormatInlineKeyboardFactory)->fromVideo($video)->build();
    $rows = $keyboard->toRequestArray()['inline_keyboard'];

    expect($rows)->toHaveCount(4);
    expect($rows[0][0]['callback_data'])->toBe(
        UploadChosenFormatButton::getCallbackDataId().'wrFsapf0Enk|||136+251-2'
    );
    expect($rows[1][0]['callback_data'])->toContain('137+251-2');
    expect($rows[2][0]['callback_data'])->toContain('251-2');
    expect($rows[0][0]['callback_data'])->not->toContain('251-0');

    $languageButton = $rows[3][0];
    expect($languageButton['text'])->toContain('French')
        ->and($languageButton['callback_data'])->toBe(
            Hasher::shortHash(ChooseYoutubeAudioButton::class).':wrFsapf0Enk'
        );
    expect(strlen($languageButton['callback_data']))->toBeLessThanOrEqual(64);

    $spanishButton = new ChooseYoutubeAudioButton('wrFsapf0Enk', 'es', 'Spanish', false);
    expect($spanishButton->getCallbackData())->toBe('wrFsapf0Enk|||es')
        ->and($spanishButton->getText())->toContain('Spanish');
});

it('switches the chat keyboard between available audio languages', function () {
    $data = collectMultiAudioMetadata();
    YoutubeVideo::createFor($data);
    $callbackId = ChooseYoutubeAudioButton::getCallbackDataId();

    $update = Update::fromJson(json_encode([
        'update_id' => 700,
        'callback_query' => [
            'id' => 'callback-audio',
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
            'message' => [
                'message_id' => 77, 'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'text' => 'Multi audio video',
            ],
            'chat_instance' => 'instance',
            'data' => $callbackId.'wrFsapf0Enk',
        ],
    ]));

    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) {
        expect($endpoint)->toEndWith('/editMessageReplyMarkup');
        $rows = json_decode($body, true)['reply_markup']['inline_keyboard'];
        expect($rows)->toHaveCount(3)
            ->and($rows[0][0]['callback_data'])->toBe(ChooseYoutubeAudioButton::getCallbackDataId().'wrFsapf0Enk|||fr')
            ->and($rows[0][0]['text'])->toContain('French');
        expect(strlen($rows[0][0]['callback_data']))->toBeLessThanOrEqual(64);

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));

    Extrasense::imaginate($update, fn () => (new ChooseYoutubeAudioButton)->handle());

    $updateSpanish = Update::fromJson(json_encode([
        'update_id' => 701,
        'callback_query' => [
            'id' => 'callback-audio-es',
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
            'message' => [
                'message_id' => 77, 'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'text' => 'Multi audio video',
            ],
            'chat_instance' => 'instance',
            'data' => $callbackId.'wrFsapf0Enk|||es',
        ],
    ]));

    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) {
        expect($endpoint)->toEndWith('/editMessageReplyMarkup');
        $rows = json_decode($body, true)['reply_markup']['inline_keyboard'];
        expect($rows)->toHaveCount(4)
            ->and(implode(' ', array_column(array_merge(...$rows), 'callback_data')))->toContain('136+251-0', '137+251-0', '251-0');
        expect(implode(' ', array_column(array_merge(...$rows), 'callback_data')))->not->toContain('251-2');

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));

    Extrasense::imaginate($updateSpanish, fn () => (new ChooseYoutubeAudioButton)->handle());
});

it('labels inline YouTube results with the selected audio language', function () {
    $data = collectMultiAudioMetadata();
    $video = YoutubeVideo::createFor($data);
    $formats = $video->formats()->get();

    $inlineUpdate = Update::fromJson(json_encode([
        'update_id' => 710,
        'inline_query' => [
            'id' => 'inline-audio',
            'offset' => '',
            'query' => 'https://youtu.be/wrFsapf0Enk',
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
        ],
    ]));

    Extrasense::imaginate($inlineUpdate, function () use ($formats) {
        $originalResult = SearchTracksHandler::resolveInlineQueryResultYoutube($formats[0], true)->toRequestArray();
        $spanishResult = SearchTracksHandler::resolveInlineQueryResultYoutube($formats[6], true)->toRequestArray();

        expect($originalResult['title'])->toContain('French')
            ->and($originalResult['title'])->toContain(__('telegram.youtube.audio.original'))
            ->and($spanishResult['title'])->toContain('Spanish');
    });
});
