<?php
// core/helpers.php — Funções auxiliares globais da aplicação
// Incluído automaticamente via core/bootstrap.php no processo de boot.

/**
 * Gera um link de navegação para o menu lateral, destacando o item ativo.
 *
 * @param string $href        Caminho relativo da rota (ex: '/dashboard').
 * @param string $svgIcon     SVG inline (conteúdo HTML, não escapado).
 * @param string $label       Texto do link.
 * @param string $currentPath Caminho atual da requisição para comparação de ativo.
 * @return string             Marcação HTML do link de navegação.
 */
function navLink(string $href, string $svgIcon, string $label, string $currentPath): string
{
    $active = ($currentPath === $href || str_starts_with($currentPath, $href . '/'));
    $base   = 'flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium transition-colors';
    $cls    = $active
        ? "$base bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300"
        : "$base text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-200";

    $safeHref  = htmlspecialchars(APP_URL . $href, ENT_QUOTES, 'UTF-8');
    $safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    // $svgIcon is trusted developer-authored inline SVG, never user input
    return "<a href=\"{$safeHref}\" class=\"{$cls}\">{$svgIcon}<span class=\"nav-label ml-1\">{$safeLabel}</span></a>";
}

/**
 * Primeira letra do nome, maiúscula e já escapada, para o avatar. Por byte, a
 * letra acentuada saía pela metade e aparecia como um caractere quebrado.
 */
function name_initial(string $name): string
{
    return htmlspecialchars(mb_strtoupper(mb_substr(trim($name), 0, 1)), ENT_QUOTES, 'UTF-8');
}

/**
 * Formata telefone brasileiro de 10 (fixo) ou 11 dígitos (celular). O que não
 * tem esse tamanho sai como foi digitado.
 */
function format_phone(?string $raw): ?string
{
    $digits = preg_replace('/\D/', '', (string) $raw);

    return match (strlen($digits)) {
        11      => sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 5), substr($digits, 7)),
        10      => sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 4), substr($digits, 6)),
        default => $raw,
    };
}

/** Valor de um campo de formulário, já escapado para a tela. */
function val(array $values, string $key): string
{
    return htmlspecialchars((string) ($values[$key] ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Data de um campo de formulário: 2000-12-31 aparece como 31/12/2000, e o que não tem esse formato sai como foi digitado. */
function date_val(array $values, string $key): string
{
    $date = preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/', '$3/$2/$1', (string) ($values[$key] ?? ''));
    return htmlspecialchars((string) $date, ENT_QUOTES, 'UTF-8');
}

/**
 * Formata um valor numérico como moeda no padrão brasileiro (R$).
 *
 * Aceita float ou string numérica. Retorna string vazia para valores inválidos.
 *
 * @param float|string $amount Valor a formatar.
 * @return string              Valor formatado, ex: "R$ 1.234,56".
 */
function format_currency(float|string $amount): string
{
    $value = is_string($amount) ? (float) str_replace(',', '.', $amount) : (float) $amount;

    if (!is_finite($value)) {
        return '';
    }

    return 'R$ ' . number_format($value, 2, ',', '.');
}
