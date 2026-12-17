<?php

namespace App\Support\Printing;

use Illuminate\Support\Str;
use Mike42\Escpos\Printer;

/**
 * Escreve linhas ESC/POS na largura real da bobina: quebra por palavra, valores alinhados à
 * direita e tudo em ASCII (a página de código varia entre fabricantes e acento vira lixo).
 */
class ThermalWriter
{
    public function __construct(
        private readonly Printer $printer,
        private readonly int $columns,
    ) {}

    /**
     * Colunas da linha: o ajuste do modelo da impressora (BranchPrinter::$columns) quando é um valor
     * plausível para a bobina, senão o padrão da largura (config/printing.php).
     */
    public static function columnsFor(int $paperWidthMm, ?int $override = null): int
    {
        $default = (int) (config('printing.columns.'.$paperWidthMm) ?: ($paperWidthMm <= 58 ? 32 : 48));

        if ($override !== null && $override >= 24 && $override <= ($paperWidthMm <= 58 ? 40 : 56)) {
            return $override;
        }

        return $default;
    }

    public function columns(): int
    {
        return $this->columns;
    }

    public function line(string $text, bool $bold = false, bool $center = false, bool $tall = false): void
    {
        $this->emit($this->wrap($text, $this->columns), $bold, $center, 1, $tall ? 2 : 1);
    }

    /** Descrição à esquerda (quebra se precisar) e valor alinhado à direita na primeira linha. */
    public function row(string $left, string $right, bool $bold = false, bool $tall = false): void
    {
        $right = trim(Str::ascii($right));
        $availableLeft = $this->columns - strlen($right) - 1;

        // Quando o valor à direita é grande demais para dividir a linha sem estourar a bobina
        // (ex.: 32 colunas em 58 mm), imprime a descrição e o valor em linhas separadas.
        if ($availableLeft < 8) {
            $leftRows = $this->wrap($left, $this->columns);
            $rightRows = array_map(
                fn (string $part) => str_pad($part, $this->columns, ' ', STR_PAD_LEFT),
                $this->wrap($right, $this->columns),
            );

            $this->emit([...$leftRows, ...$rightRows], $bold, false, 1, $tall ? 2 : 1);

            return;
        }

        $rows = $this->wrap($left, $availableLeft);
        $rows[0] = $rows[0].str_repeat(' ', max(1, $this->columns - strlen($rows[0]) - strlen($right))).$right;

        $this->emit($rows, $bold, false, 1, $tall ? 2 : 1);
    }

    /** Linha em destaque: usa o maior tamanho (até $size) em que o texto cabe sem quebrar. */
    public function large(string $text, int $size = 2): void
    {
        $text = Str::ascii($text);
        $width = $this->fittingSize($text, $size);

        $this->emit($this->wrap($text, intdiv($this->columns, $width)), true, true, $width, max(2, $width));
    }

    /** Faixa preta de ponta a ponta. Impressora sem modo reverso imprime só o texto em destaque. */
    public function banner(string $text): void
    {
        $text = Str::ascii($text);
        $width = $this->fittingSize($text, 2);
        $columns = intdiv($this->columns, $width);
        $rows = array_map(fn (string $row) => str_pad($row, $columns, ' ', STR_PAD_BOTH), $this->wrap($text, $columns));

        $this->printer->setReverseColors(true);
        $this->emit($rows, true, false, $width, 2);
        $this->printer->setReverseColors(false);
    }

    /** Total em fonte dupla, com o valor na mesma linha quando couber. */
    public function total(string $label, string $value): void
    {
        $label = trim(Str::ascii($label));
        $value = trim(Str::ascii($value));
        $width = $this->fittingSize($label.' '.$value, 2);
        $effectiveColumns = intdiv($this->columns, $width);

        if (strlen($label) + 1 + strlen($value) <= $effectiveColumns) {
            $gap = $effectiveColumns - strlen($label) - strlen($value);
            $this->emit([$label.str_repeat(' ', $gap).$value], true, false, $width, 2);

            return;
        }

        $rows = [
            ...$this->wrap($label, $this->columns),
            ...array_map(
                fn (string $part) => str_pad($part, $this->columns, ' ', STR_PAD_LEFT),
                $this->wrap($value, $this->columns),
            ),
        ];

        $this->emit($rows, true, false, 1, 2);
    }

    /**
     * Texto que não pode ser partido por palavra (endereço de site, chave): centralizado, e só quebrado
     * em pedaços do tamanho da linha se for maior que a bobina, em vez de deixar a impressora decidir.
     */
    public function unbroken(string $text, bool $center = true): void
    {
        $text = trim(Str::ascii($text));
        $rows = $text === '' ? [] : str_split($text, $this->columns);

        $this->emit($rows, false, $center, 1, 1);
    }

    /** Pontos (dots) por linha: Font A ocupa 12 pontos por coluna (58 mm = 384, 80 mm = 576). */
    public function dots(): int
    {
        return $this->columns * 12;
    }

    /** Maior módulo de QR Code (3 a 6) que cabe na bobina com margem, para os dados e a correção L. */
    public function qrModuleSize(string $data): int
    {
        $version = QrCodeFit::version(strlen($data));

        for ($module = 6; $module > 2; $module--) {
            if ((17 + 4 * $version + 8) * $module <= $this->dots()) {
                return $module;
            }
        }

        return 2;
    }

    public function divider(string $character = '-'): void
    {
        $this->printer->text(str_repeat($character, $this->columns)."\n");
    }

    private function fittingSize(string $text, int $size): int
    {
        while ($size > 1 && strlen($text) > intdiv($this->columns, $size)) {
            $size--;
        }

        return $size;
    }

    /** @param array<int, string> $rows */
    private function emit(array $rows, bool $bold, bool $center, int $width, int $height): void
    {
        $this->printer->setJustification($center ? Printer::JUSTIFY_CENTER : Printer::JUSTIFY_LEFT);
        $this->printer->setEmphasis($bold);

        if ($width > 1 || $height > 1) {
            $this->printer->setTextSize($width, $height);
        }

        foreach ($rows as $row) {
            $this->printer->text($row."\n");
        }

        if ($width > 1 || $height > 1) {
            $this->printer->setTextSize(1, 1);
        }

        $this->printer->setEmphasis(false);
        $this->printer->setJustification(Printer::JUSTIFY_LEFT);
    }

    /**
     * Mantém o recuo da primeira linha nas seguintes; palavra maior que a linha é partida.
     *
     * @return array<int, string>
     */
    private function wrap(string $text, int $columns): array
    {
        $rows = [];

        // Quebra antes de converter: Str::ascii troca a quebra de linha por espaço.
        foreach (preg_split('/\R/', rtrim($text)) ?: [''] as $paragraph) {
            $paragraph = Str::ascii($paragraph);
            $indent = str_repeat(' ', strspn($paragraph, ' '));
            $wrapped = wordwrap(ltrim($paragraph), max(1, $columns - strlen($indent)), "\n", true);

            foreach (explode("\n", $wrapped) as $row) {
                $rows[] = $indent.$row;
            }
        }

        return $rows;
    }
}
