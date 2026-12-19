<?php

/*
|--------------------------------------------------------------------------
| Application Routes
|--------------------------------------------------------------------------
|
| Here is where you can register all of the routes for an application.
| It's a breeze. Simply tell Laravel the URIs it should respond to
| and give it the controller to call when that URI is requested.
|
*/

Route::group(['middleware' => ['web']], function() {
	Route::get('/', 'PlayerController@summary');

	Route::resource('matches', 'MatchController');
	Route::resource('players', 'PlayerController');
	Route::resource('teams', 'TeamController');
	Route::resource('seasons', 'SeasonController');

	Route::get('matches/create', 'AdminController@createMatch');
	Route::post('matches', 'AdminController@storeMatch');
});

Route::group(['prefix' => 'api'], function() {
	Route::get('players', 'DataController@players');
	Route::get('players/{player}', 'DataController@player');
	Route::get('seasons', 'DataController@seasons');
	Route::get('seasons/{season}', 'DataController@seasons');
	Route::group(['prefix' => 'v2'], function() {
		Route::get('seasons', 'DataController@allSeasons');
		Route::get('seasons/{year}', 'DataController@seasons');
	});
	Route::get('matches', 'DataController@matches');
	Route::get('venues', 'DataController@venues');
	Route::get('match-prices', 'MatchPriceController@index');

	Route::group(['middleware' => [
		\Illuminate\Auth\Middleware\Authenticate::class . ':sanctum',
		\Illuminate\Routing\Middleware\SubstituteBindings::class,
	]], function() {
		Route::post('payments', 'PaymentController@store');
		Route::post('match-prices', 'MatchPriceController@store');
		Route::patch('match-prices/{matchPrice:start_date}', 'MatchPriceController@update')
			->where('matchPrice', '\d{4}-\d{2}-\d{2}');
		Route::delete('match-prices/{matchPrice:start_date}', 'MatchPriceController@destroy')
			->where('matchPrice', '\d{4}-\d{2}-\d{2}');
	});
});
