<?php

namespace Database\Seeders\Demo;

use App\Models\Customer;
use App\Models\Image;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use Illuminate\Database\Seeder;

/**
 * The base of a seeder of the sample data of one area. Put each seeder in this directory, with
 * a name that ends with "Seeder". DemoSeeder runs them after its own data, in alphabetical
 * order. Find the sample records of DemoSeeder with the functions below.
 */
abstract class AreaSeeder extends Seeder
{
    abstract public function run(): void;

    protected function customer(string $email): Customer
    {
        return Customer::where('email', $email)->firstOrFail();
    }

    protected function image(string $name): Image
    {
        return Image::where('name', $name)->firstOrFail();
    }

    protected function plan(string $name): Plan
    {
        return Plan::where('name', $name)->firstOrFail();
    }

    protected function server(string $name): Server
    {
        return Server::where('name', $name)->firstOrFail();
    }

    protected function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    protected function website(string $name): Website
    {
        return Website::where('name', $name)->firstOrFail();
    }
}
