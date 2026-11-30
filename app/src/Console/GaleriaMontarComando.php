<?php

declare(strict_types=1);

namespace Pbl\Console;

use Pbl\Galeria\MontadorDaGaleria;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dono: monta os pacotes e o `catalogo.json` da galeria de peles a partir de uma pasta de peles (padrão `galeria/`). Não assina:
 * a assinatura (`bin/pbl assinar saida/catalogo.json --chave-privada=...`) é um passo à parte, com a chave de uso (ADR 0048).
 */
#[AsCommand(name: 'galeria-montar', description: 'Dono: monta os pacotes .zip e o catalogo.json da galeria de peles (sem assinar)')]
final class GaleriaMontarComando extends Command
{
    protected function configure(): void
    {
        $this->addOption('origem', null, InputOption::VALUE_REQUIRED, 'Pasta com uma pasta por pele (cada uma com pele.json)', 'galeria');
        $this->addOption('saida', null, InputOption::VALUE_REQUIRED, 'Pasta onde gravar os pacotes e o catálogo', 'galeria-saida');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $r = (new MontadorDaGaleria())->montar((string) $input->getOption('origem'), (string) $input->getOption('saida'));
        foreach ($r['erros'] as $e) {
            $output->writeln("<error>{$e}</error>");
        }
        if ($r['catalogo'] === null) {
            return Command::FAILURE;
        }
        foreach ($r['pacotes'] as $p) {
            $output->writeln('Pacote: ' . basename($p));
        }
        $output->writeln('Catálogo: ' . $r['catalogo'] . ' (' . count($r['pacotes']) . ' pele(s)). Falta assinar.');

        return Command::SUCCESS;
    }
}
