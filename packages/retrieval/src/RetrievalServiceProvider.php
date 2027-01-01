<?php

declare(strict_types=1);

namespace Citable\Retrieval;

use Citable\Retrieval\Answer\Answerer;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Record\AnswerRecorder;
use Citable\Retrieval\Record\DatabaseAnswerRecorder;
use Citable\Retrieval\Record\DatabaseSearchRecorder;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Rerank\Reranker;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;

final class RetrievalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/retrieval.php', 'retrieval');

        $this->app->singleton(RankingRegistry::class, static fn (): RankingRegistry => RankingRegistry::withShippedVersions());

        $this->app->singleton(Settings::class, static function (Container $app): Settings {
            $config = $app->make(Repository::class)->get('retrieval');

            return Settings::fromArray(is_array($config) ? $config : []);
        });

        $this->app->singleton(SearchRecorder::class, static fn (Container $app): SearchRecorder => new DatabaseSearchRecorder(
            $app->make(ConnectionResolverInterface::class),
            $app->make(Settings::class)->connection,
        ));

        $this->app->singleton(Retriever::class, static fn (Container $app): Retriever => new Retriever(
            $app->make(ConnectionResolverInterface::class),
            $app->make(RankingRegistry::class),
            $app->make(SearchRecorder::class),
            $app->make(Settings::class),
            // Optional: only the fused mode with rerank needs one, and it is refused without.
            $app->bound(Reranker::class) ? $app->make(Reranker::class) : null,
        ));

        $this->app->singleton(AnswerRecorder::class, static fn (Container $app): AnswerRecorder => new DatabaseAnswerRecorder(
            $app->make(ConnectionResolverInterface::class),
            $app->make(Settings::class)->connection,
        ));

        // Built anew each time, so it holds the writer bound now and not an earlier one.
        $this->app->bind(Answerer::class, static fn (Container $app): Answerer => new Answerer(
            $app->make(Retriever::class),
            $app->make(AnswerRecorder::class),
            $app->make(Settings::class),
            $app->bound(Writer::class) ? $app->make(Writer::class) : null,
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/retrieval.php' => $this->app->configPath('retrieval.php'),
            ], 'retrieval-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'retrieval-migrations');
        }
    }
}
