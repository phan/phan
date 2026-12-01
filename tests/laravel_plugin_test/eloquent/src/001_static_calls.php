<?php

use App\Models\BaseModel;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Models\Video;
use Illuminate\Database\Eloquent\Model;

/**
 * Calls that a model forwards to its query builder (Model::__callStatic() and Model::__call())
 *
 * @param list<int> $ids
 * @param int|list<int> $id_or_ids
 * @param class-string<Model> $model_class
 */
function static_calls(int $id, array $ids, $unknown, int|array $id_or_ids, User|Video $user_or_video, User|BaseModel $user_or_base, string $model_class): void
{
    $query = User::query();                          '@phan-debug-var $query';
    $where = User::where('name', 'x');               '@phan-debug-var $where';
    $first = User::where('name', 'x')->first();      '@phan-debug-var $first';
    $find = User::find($id);                         '@phan-debug-var $find';
    $find_many = User::find($ids);                   '@phan-debug-var $find_many';
    // The arguments do not decide the conditional return type of find(): unknown
    $find_unknown = User::find($unknown);            '@phan-debug-var $find_unknown';
    $find_either = User::find($id_or_ids);           '@phan-debug-var $find_either';
    $find_or_fail = User::findOrFail($id);           '@phan-debug-var $find_or_fail';
    $first2 = User::first();                         '@phan-debug-var $first2';
    $first_where = User::firstWhere('name', 'x');    '@phan-debug-var $first_where';
    $first_or_fail = User::firstOrFail();            '@phan-debug-var $first_or_fail';
    $create = User::create(['name' => 'x']);         '@phan-debug-var $create';
    $first_or_create = User::firstOrCreate(['name' => 'x']); '@phan-debug-var $first_or_create';
    $all = User::all();                              '@phan-debug-var $all';
    $with = User::with('posts')->get();              '@phan-debug-var $with';
    $ordered = User::orderBy('name')->get();         '@phan-debug-var $ordered';
    $where_in = User::whereIn('id', $ids);           '@phan-debug-var $where_in';
    $count = User::count();                          '@phan-debug-var $count';
    $exists = User::exists();                        '@phan-debug-var $exists';
    $sql = User::toSql();                            '@phan-debug-var $sql';
    $pluck = User::pluck('name');                    '@phan-debug-var $pluck';
    // A dynamic where
    $where_email = User::whereEmail('a@example.com'); '@phan-debug-var $where_email';
    // Not in $passthru: Builder::__call() returns the builder
    $columns = User::getColumns();                   '@phan-debug-var $columns';
    // Instance calls
    $instance = (new User())->where('name', 'x');    '@phan-debug-var $instance';
    // A static method of the model keeps its own type
    $team = Team::create(['name' => 'x']);           '@phan-debug-var $team';
    // Unknown method: unknown, and not reported (as without the plugin: a package may add a macro)
    $nonsense = User::nonsense();                    '@phan-debug-var $nonsense';
    // An abstract model, a union where a class does not resolve, a dynamic class-string: unknown
    $abstract = BaseModel::where('name', 'x');       '@phan-debug-var $abstract';
    $partial = $user_or_base->where('name', 'x');    '@phan-debug-var $partial';
    $dynamic = $model_class::where('name', 'x');     '@phan-debug-var $dynamic';
    // A union of models that all resolve
    $union = $user_or_video->where('name', 'x');     '@phan-debug-var $union';

    // Builders of the application
    $post_builder = Post::where('title', 'x');       '@phan-debug-var $post_builder';
    $published = Post::published();                 '@phan-debug-var $published';
    $post = Post::find($id);                         '@phan-debug-var $post';
    $comment_builder = Comment::approved();          '@phan-debug-var $comment_builder';
    $comment = Comment::where('a', 1)->first();      '@phan-debug-var $comment';
    $video_builder = Video::where('a', 1);           '@phan-debug-var $video_builder';

    // A trait with (at)mixin Collection: the call still goes to the builder at run time
    $servers = Server::where('name', 'x')->get();    '@phan-debug-var $servers';
    // ... and a method of Collection that the builder does not have keeps today's (at)mixin method (an instance method)
    Server::merge([]);

    // Still reported
    User::find();
    User::limit('ten');
    User::where('name', 'x')->first()?->save('extra');
}
