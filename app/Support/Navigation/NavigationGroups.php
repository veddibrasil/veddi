<?php

namespace App\Support\Navigation;

/**
 * Junta as abas já filtradas por permissão em grupos de dois níveis (Estoque, Financeiro).
 * Nunca libera aba nova: só reorganiza o que `tabs()` do módulo devolveu.
 */
class NavigationGroups
{
    /**
     * @param  array<string, array{label: string, icon: string, keys: list<string>}>  $definition
     * @param  array<string, array{label: string, route: string, icon: string}>  $tabs
     * @return array<string, array{label: string, icon: string, tabs: array<string, array{label: string, route: string, icon: string}>}>
     */
    public static function build(array $definition, array $tabs): array
    {
        $groups = [];

        foreach ($definition as $key => $group) {
            $groupTabs = array_intersect_key($tabs, array_flip($group['keys']));

            if ($groupTabs !== []) {
                // Grupo de uma aba só leva o nome da aba: menu, aba e título da tela seguem iguais.
                $label = count($groupTabs) === 1 ? reset($groupTabs)['label'] : $group['label'];
                $groups[$key] = ['label' => $label, 'icon' => $group['icon'], 'tabs' => $groupTabs];
            }
        }

        return $groups;
    }
}
