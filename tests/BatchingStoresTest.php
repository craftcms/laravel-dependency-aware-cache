<?php

use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

dataset('stores', ['database', 'redis']);

/**
 * Makes the given store the default one. Redis tests are skipped when Redis
 * isn't reachable, and use their own database per parallel test process.
 */
function useStore(string $store): void
{
    if ($store === 'database') {
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
    } else {
        config([
            'database.redis.client' => env('REDIS_CLIENT', 'phpredis'),
            'database.redis.cache' => [
                'host' => env('REDIS_HOST', '127.0.0.1'),
                'port' => env('REDIS_PORT', 6379),
                'database' => 15 - (int) ParallelTesting::token(),
            ],
        ]);

        try {
            Redis::connection('cache')->ping();
        } catch (Throwable $e) {
            if (env('CI')) {
                throw $e;
            }

            test()->markTestSkipped('Redis is not available.');
        }
    }

    config(['cache.default' => $store]);
    DependencyCache::clear();
}

test('setMultiple without a ttl stores every value', function (string $store) {
    useStore($store);

    expect(DependencyCache::setMultiple(['n' => 5, 'string' => 'value', 'array' => ['a' => 1]]))->toBeTrue()
        // Redis returns numbers as strings, like it does for forever()
        ->and(DependencyCache::many(['n', 'string', 'array']))->toEqual(['n' => 5, 'string' => 'value', 'array' => ['a' => 1]])
        ->and(DependencyCache::increment('n'))->toBe(6);
})->with('stores');

test('setMultiple with a ttl stores every value with that ttl', function (string $store) {
    useStore($store);

    expect(DependencyCache::setMultiple(['a' => 'a', 'b' => 'b'], 60))->toBeTrue()
        ->and(DependencyCache::many(['a', 'b']))->toBe(['a' => 'a', 'b' => 'b']);

    if ($store === 'redis') {
        expect(DependencyCache::getStore()->connection()->ttl(DependencyCache::getPrefix().'b'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    } else {
        $this->travel(61)->seconds();
        expect(DependencyCache::many(['a', 'b']))->toBe(['a' => null, 'b' => null]);
    }
})->with('stores');

test('deleteMultiple deletes every key, including keys a generator repeats', function (string $store) {
    useStore($store);

    DependencyCache::setMultiple(['a' => 'a', 'b' => 'b', 'c' => 'c']);

    DependencyCache::deleteMultiple((function () {
        yield 'a';
        yield 'b';
        yield 'a';
    })());

    expect(DependencyCache::many(['a', 'b', 'c']))->toBe(['a' => null, 'b' => null, 'c' => 'c']);
})->with('stores');

test('invalidating several tags invalidates values tagged with any of them', function (string $store) {
    useStore($store);

    DependencyCache::put('first', 'value', dependency: new TagDependency(['a', 'b', 'c']));
    DependencyCache::put('second', 'value', dependency: new TagDependency(['a', 'b']));
    DependencyCache::put('third', 'value', dependency: new TagDependency(['d']));

    expect(DependencyCache::many(['first', 'second', 'third']))->toBe(['first' => 'value', 'second' => 'value', 'third' => 'value']);

    TagDependency::invalidate(['b', 'c']);

    expect(DependencyCache::many(['first', 'second', 'third']))->toBe(['first' => null, 'second' => null, 'third' => 'value']);
})->with('stores');

test('the database store writes missing tags and invalidates tags in one query', function () {
    useStore('database');

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    // Read the tags, write the missing ones, write the value.
    DependencyCache::put('foo', 'value', dependency: new TagDependency(['a', 'b', 'c']));
    expect($queries)->toBe(3);

    $queries = 0;
    TagDependency::invalidate(['a', 'b', 'c']);
    expect($queries)->toBe(1);
})->skip(version_compare(Application::VERSION, '13.45.0', '<'), 'Laravel batches database cache writes and deletes from 13.45.0.');

test('the redis store writes missing tags and invalidates tags in one pipeline', function () {
    useStore('redis');

    // Pipelined commands skip the connection's events, so only keys written or deleted one at a time show up here.
    $commands = [];
    $connection = DependencyCache::getStore()->connection();
    $connection->setEventDispatcher(app('events'));
    $connection->listen(function (CommandExecuted $event) use (&$commands) {
        $commands[] = strtolower($event->command);
    });

    DependencyCache::put('foo', 'value', dependency: new TagDependency(['a', 'b', 'c']));
    TagDependency::invalidate(['a', 'b', 'c']);

    expect($commands)->toBe(['mget', 'set'])
        ->and(DependencyCache::get('foo'))->toBeNull();
})->skip(version_compare(Application::VERSION, '13.44.0', '<'), 'Laravel batches Redis cache writes and deletes from 13.44.0.');
