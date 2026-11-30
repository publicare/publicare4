<?php

declare(strict_types=1);

namespace Pbl\Console;

use Pbl\Caminhos;
use Pbl\Conteudo\Modelos;
use Pbl\Instalacao\Instalador;
use Pbl\Instalacao\PelesDistribuidas;
use Pbl\Instalacao\PreparoDeBanco;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

#[AsCommand(name: 'instalar', description: 'Instala o PBL4 (SQLite por padrão; MySQL, MariaDB ou PostgreSQL com --banco)')]
final class InstalarComando extends Command
{
    public function __construct(private readonly Caminhos $caminhos)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('nome', null, InputOption::VALUE_REQUIRED, 'Nome do site', 'Meu site PBL4');
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Domínio principal', 'localhost');
        $this->addOption('admin-login', null, InputOption::VALUE_REQUIRED, 'Cria um administrador com esse login (a senha é pedida de forma oculta)');
        $this->addOption('admin-senha-provisoria', null, InputOption::VALUE_NONE, 'A senha do administrador é provisória: a pessoa precisa trocá-la no primeiro acesso (exige --admin-login)');
        $this->addOption('admin-email', null, InputOption::VALUE_REQUIRED, 'E-mail do administrador');
        $this->addOption('modelos', null, InputOption::VALUE_REQUIRED, 'Modelos opcionais a ativar, separados por vírgula (' . implode(', ', Modelos::NOMES) . ' ou todos)');
        $this->addOption('admin-nome', null, InputOption::VALUE_REQUIRED, 'Nome do administrador');
        $this->addOption('banco', null, InputOption::VALUE_REQUIRED, 'Banco de dados: sqlite (padrão), mysql (também MariaDB) ou pgsql', 'sqlite');
        $this->addOption('banco-host', null, InputOption::VALUE_REQUIRED, 'Servidor do banco (mysql e pgsql)');
        $this->addOption('banco-porta', null, InputOption::VALUE_REQUIRED, 'Porta do banco (padrão do banco)');
        $this->addOption('banco-nome', null, InputOption::VALUE_REQUIRED, 'Nome do banco (o banco precisa existir e estar vazio)');
        $this->addOption('banco-usuario', null, InputOption::VALUE_REQUIRED, 'Usuário do banco');
        $this->addOption('banco-senha-env', null, InputOption::VALUE_REQUIRED, 'Variável de ambiente com a senha do banco (sem ela, o comando pergunta)', 'PBL_BANCO_SENHA');
        $this->addOption('banco-schema', null, InputOption::VALUE_REQUIRED, 'PostgreSQL: schema');
        $this->addOption('banco-aceitar-rede-privada', null, InputOption::VALUE_NONE, 'Confirma que o servidor do banco fica numa rede privada (10.x, 172.16-31.x, 192.168.x…)');
        $this->addOption('banco-tls', null, InputOption::VALUE_REQUIRED, 'desligado | preferir | exigir', 'desligado');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $admin = null;
            if ((bool) $input->getOption('admin-senha-provisoria') && $input->getOption('admin-login') === null) {
                throw new \InvalidArgumentException('--admin-senha-provisoria só vale junto com --admin-login');
            }
            if ($input->getOption('admin-login') !== null) {
                $ajudante = new QuestionHelper();
                $pergunta = static fn (string $texto): Question => (new Question($texto))->setHidden(true)->setHiddenFallback(true);
                $senha = (string) $ajudante->ask($input, $output, $pergunta('Senha do administrador: '));
                if (!hash_equals($senha, (string) $ajudante->ask($input, $output, $pergunta('Repita a senha: ')))) {
                    throw new \InvalidArgumentException('As senhas não conferem');
                }
                $admin = [
                    'login' => (string) $input->getOption('admin-login'),
                    'email' => (string) $input->getOption('admin-email'),
                    'nome' => (string) ($input->getOption('admin-nome') ?? $input->getOption('admin-login')),
                    'senha' => $senha,
                    'provisoria' => (bool) $input->getOption('admin-senha-provisoria'),
                ];
            }
            $banco = (string) $input->getOption('banco');
            if (!in_array($banco, ['sqlite', 'mysql', 'pgsql'], true)) {
                throw new \InvalidArgumentException('--banco deve ser sqlite, mysql ou pgsql');
            }
            if ($banco !== 'sqlite') {
                $senhaDoBanco = getenv((string) $input->getOption('banco-senha-env'));
                if ($senhaDoBanco === false || $senhaDoBanco === '') {
                    $senhaDoBanco = (string) (new QuestionHelper())->ask($input, $output, (new Question('Senha do banco: '))->setHidden(true)->setHiddenFallback(true));
                }
                $erroDoBanco = PreparoDeBanco::preparar(
                    $this->caminhos, $banco, (string) $input->getOption('banco-host'), (string) $input->getOption('banco-porta'), (string) $input->getOption('banco-nome'),
                    (string) $input->getOption('banco-usuario'), $senhaDoBanco, (string) $input->getOption('banco-schema'), (string) $input->getOption('banco-tls'), (bool) $input->getOption('banco-aceitar-rede-privada'),
                );
                if ($erroDoBanco !== null) {
                    throw new \RuntimeException($erroDoBanco);
                }
            }
            $escolhidos = array_values(array_filter(array_map('trim', explode(',', strtolower((string) $input->getOption('modelos')))), static fn (string $m): bool => $m !== ''));
            if (in_array('todos', $escolhidos, true)) {
                $escolhidos = Modelos::NOMES;
            }
            (new Instalador($this->caminhos))->instalar((string) $input->getOption('nome'), (string) $input->getOption('host'), $admin, $escolhidos, PelesDistribuidas::PADRAO);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $output->writeln('PBL4 instalado. Publique as páginas com: bin/pbl publicar' . ($admin === null ? '. Crie uma conta com: bin/pbl usuario criar' : '. Entre em /_pbl/entrar' . ($admin['provisoria'] ? ' (a senha é provisória: será pedida a troca no primeiro acesso)' : '')));

        return Command::SUCCESS;
    }
}
