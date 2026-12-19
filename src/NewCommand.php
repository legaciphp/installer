<?php

namespace Legaci\Installer;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Creates a Legaci app the way a person would by hand: the starter from
 * Packagist, its name in .env, a migrated database, a demo user, and a first
 * commit. With --nuxt, the API goes in <name>/backend and the Nuxt starter kit
 * in <name>/frontend, with its packages installed and its client generated from the
 * new API.
 */
final class NewCommand extends Command
{
    private const NUXT_KIT = 'https://github.com/legaciphp/nuxt.git';

    private SymfonyStyle $io;

    protected function configure(): void
    {
        $this->setName('new')
            ->setDescription('Create a new Legaci app')
            ->addArgument('name', InputArgument::REQUIRED, 'The folder to create, such as "shop"')
            ->addOption('nuxt', null, InputOption::VALUE_NONE, 'Add the Nuxt starter kit: the API goes in <name>/backend and the frontend in <name>/frontend')
            ->addOption('dev', null, InputOption::VALUE_NONE, 'Use the main branches of Legaci instead of its releases')
            ->addOption('no-git', null, InputOption::VALUE_NONE, "Don't start a Git repository");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $name = (string) $input->getArgument('name');
        $nuxt = (bool) $input->getOption('nuxt');
        $dev = (bool) $input->getOption('dev');
        $root = getcwd().DIRECTORY_SEPARATOR.$name;
        $backend = $nuxt ? "$root/backend" : $root;
        $frontend = "$root/frontend";

        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            $this->io->error('Name the app with letters, digits, dots, dashes, and underscores, such as "shop" or "my-shop".');

            return self::FAILURE;
        }

        if (file_exists($root)) {
            $this->io->error("The folder [$name] already exists.");

            return self::FAILURE;
        }

        $composer = $this->find('composer', 'Composer, from https://getcomposer.org');
        $git = $input->getOption('no-git') && ! $nuxt ? null : $this->find('git', 'Git', required: $nuxt);
        $npm = $nuxt ? $this->find('npm', 'npm, which comes with Node.js 22.22 or later') : null;

        if ($composer === null || ($nuxt && ($git === null || $npm === null))) {
            return self::FAILURE;
        }

        try {
            if ($nuxt) {
                mkdir($root);
            }

            $this->step('Creating the API from legaci/legaci', function () use ($composer, $backend, $dev) {
                $package = $dev ? ['legaci/legaci:dev-main', '--stability=dev'] : ['legaci/legaci'];
                $this->exec([$composer, 'create-project', ...$package, $backend, '--no-interaction', '--remove-vcs'], dirname($backend));

                if ($dev) {
                    $this->exec([$composer, 'config', 'minimum-stability', 'dev'], $backend);
                    $this->exec([$composer, 'require', 'legaci/framework:dev-main', '--no-interaction'], $backend);
                }
            });

            $this->step('Naming it in .env', fn () => $this->setEnv("$backend/.env", 'APP_NAME', $this->title($name)));
            $this->step('Creating the database', fn () => $this->exec([PHP_BINARY, 'legaci', 'migrate'], $backend));
            $demoUser = $this->step('Adding a demo user', fn () => $this->exec([PHP_BINARY, 'legaci', 'accounts:demo-user'], $backend));

            if ($nuxt) {
                $this->step('Adding the Nuxt starter kit', function () use ($git, $frontend, $dev) {
                    $this->exec([$git, 'clone', '--quiet', '--depth', '1', '--branch', $dev ? 'main' : $this->latestTag($git), self::NUXT_KIT, $frontend], dirname($frontend));
                    $this->delete("$frontend/.git");
                    // The kit reads the API from ../my-api by default; here it sits in ../backend.
                    $package = "$frontend/package.json";
                    file_put_contents($package, str_replace('${LEGACI_API:-../my-api}', '${LEGACI_API:-../backend}', (string) file_get_contents($package)));
                    copy("$frontend/.env.example", "$frontend/.env");
                });
                $this->step('Installing its packages', fn () => $this->exec([$npm, 'install', '--no-audit', '--no-fund'], $frontend));
                $this->step("Generating its API client from the app's API", fn () => $this->exec([$npm, 'run', 'sdk'], $frontend));
            }

            if ($git !== null && ! $input->getOption('no-git')) {
                $this->step('Starting a Git repository', fn () => $this->initGit($git, $root, $this->title($name)));
            }
        } catch (RuntimeException $e) {
            $this->io->error($e->getMessage());

            return self::FAILURE;
        }

        $this->io->success($this->title($name)." is ready in $name/.");
        $this->io->writeln(array_map(fn (string $line) => "  $line", array_filter(explode("\n", trim($demoUser)), fn (string $line) => ! str_starts_with($line, 'Sign in with'))));
        $this->io->newLine();

        $this->io->writeln($nuxt ? [
            '  Start the API, then the frontend in another terminal:',
            '',
            "    cd $name/backend && php legaci serve",
            "    cd $name/frontend && npm run dev",
            '',
            '  Open http://localhost:3000 and sign in with the demo user.',
        ] : [
            '  Start it:',
            '',
            "    cd $name && php legaci serve",
            '',
            '  Then POST /auth/login with the demo user, or see every route with php legaci route:list.',
        ]);
        $this->io->newLine();

        return self::SUCCESS;
    }

    /**
     * Run one step, saying what it is and that it worked.
     *
     * @template T
     *
     * @param  callable(): T  $step
     * @return T
     */
    private function step(string $label, callable $step): mixed
    {
        $this->io->write("  $label … ");
        $result = $step();
        $this->io->writeln('<info>done</info>');

        return $result;
    }

    /**
     * Run a command and return its output. Its output shows with -v; when it
     * fails, the error shows what it printed.
     *
     * @param  list<string>  $command
     */
    private function exec(array $command, string $cwd): string
    {
        $process = new Process($command, $cwd, timeout: null);
        $process->run(function (string $type, string $buffer) {
            if ($this->io->isVerbose()) {
                $this->io->write($buffer);
            }
        });

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf("[%s] failed:\n\n%s", implode(' ', [basename($command[0]), ...array_slice($command, 1)]), trim($process->getErrorOutput()."\n".$process->getOutput())));
        }

        return $process->getOutput();
    }

    private function find(string $name, string $what, bool $required = true): ?string
    {
        $path = (new ExecutableFinder())->find($name);

        if ($path === null && $required) {
            $this->io->error("Install $what, then run this again.");
        }

        return $path;
    }

    /**
     * The newest release of the Nuxt kit, such as v0.3.0.
     */
    private function latestTag(string $git): string
    {
        preg_match_all('#refs/tags/(v\d+\.\d+\.\d+)$#m', $this->exec([$git, 'ls-remote', '--tags', '--refs', self::NUXT_KIT], getcwd()), $matches);
        $tags = $matches[1];
        usort($tags, fn (string $a, string $b) => version_compare(substr($b, 1), substr($a, 1)));

        return $tags[0] ?? 'main';
    }

    private function initGit(string $git, string $root, string $title): void
    {
        $this->exec([$git, 'init', '--quiet', '--initial-branch=main'], $root);
        $this->exec([$git, 'add', '--all'], $root);

        try {
            $this->exec([$git, 'commit', '--quiet', '--message', "Create $title with Legaci"], $root);
        } catch (RuntimeException) {
            // Usually Git doesn't know who you are yet; the files are staged for your first commit.
            $this->io->write('<comment>staged, not committed: set git config user.name and user.email, then commit</comment> … ');
        }
    }

    /**
     * Set KEY=value in a .env file, quoting values with spaces.
     */
    private function setEnv(string $file, string $key, string $value): void
    {
        $line = $key.'='.(preg_match('/[\s#"\'$]/', $value) ? '"'.addcslashes($value, '"\\$').'"' : $value);
        $contents = (string) file_get_contents($file);
        $contents = preg_match("/^$key=.*$/m", $contents)
            ? preg_replace("/^$key=.*$/m", str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $contents, 1)
            : rtrim($contents)."\n$line\n";

        file_put_contents($file, $contents);
    }

    /**
     * "my-shop" becomes "My Shop".
     */
    private function title(string $name): string
    {
        return ucwords(str_replace(['-', '_', '.'], ' ', $name));
    }

    private function delete(string $path): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($path);
    }
}
