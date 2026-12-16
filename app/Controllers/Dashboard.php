<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use App\Models\VisitasModel;
use App\Models\AgendaModel;
use App\Models\FieldsModel;
use App\Models\EquipamentosModel;
use App\Models\ChamadoModel;

class Dashboard extends BaseController
{
    public function index()
    {
        $visitas = new VisitasModel();
        $agenda = new AgendaModel();
        $field = new FieldsModel();
        $db = \Config\Database::connect();

        $usuarioSetor = strtoupper(trim(session()->get('usuario_setor') ?? ''));
        $isSetec = ($usuarioSetor === 'SETEC');

        $mesesNomesCompletos = [
            1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
            5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
            9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'
        ];
        $mesesNomesAbrev = [
            1 => 'Jan', 2 => 'Fev', 3 => 'Mar', 4 => 'Abr',
            5 => 'Mai', 6 => 'Jun', 7 => 'Jul', 8 => 'Ago',
            9 => 'Set', 10 => 'Out', 11 => 'Nov', 12 => 'Dez'
        ];

        // Obter meses disponíveis com registros em agendas
        $mesesRows = $agenda
            ->select('EXTRACT(YEAR FROM "Data") as ano, EXTRACT(MONTH FROM "Data") as mes, COUNT(*) as total')
            ->where('"Data" IS NOT NULL')
            ->groupBy('ano, mes')
            ->orderBy('ano', 'DESC')
            ->orderBy('mes', 'DESC')
            ->findAll();

        $mesesDisponiveis = [];
        foreach ($mesesRows as $mr) {
            $mNum = (int) $mr['mes'];
            $yNum = (int) $mr['ano'];
            if ($mNum >= 1 && $mNum <= 12 && $yNum > 2000) {
                $mesesDisponiveis[] = [
                    'mes' => $mNum,
                    'ano' => $yNum,
                    'total' => (int) $mr['total'],
                    'label' => ($mesesNomesCompletos[$mNum] ?? 'Mês ' . $mNum) . ' / ' . $yNum,
                    'label_curto' => ($mesesNomesAbrev[$mNum] ?? 'M' . $mNum) . '/' . substr((string) $yNum, 2),
                ];
            }
        }

        // Definir mês e ano selecionados
        $periodoParam = $this->request->getGet('periodo') 
            ?? $this->request->getGet('mes_ano') 
            ?? ($_GET['periodo'] ?? ($_GET['mes_ano'] ?? null));

        if (!empty($periodoParam) && preg_match('/^(\d{1,2})[-_\/](\d{4})$/', trim($periodoParam), $matches)) {
            $mesAtual = (int) $matches[1];
            $anoAtual = (int) $matches[2];
        } elseif (!empty($periodoParam) && preg_match('/^(\d{4})[-_\/](\d{1,2})$/', trim($periodoParam), $matches)) {
            $anoAtual = (int) $matches[1];
            $mesAtual = (int) $matches[2];
        } elseif ($this->request->getGet('mes') !== null || isset($_GET['mes'])) {
            $mesAtual = (int) ($this->request->getGet('mes') ?? $_GET['mes']);
            $anoAtual = (int) ($this->request->getGet('ano') ?? ($_GET['ano'] ?? date('Y')));
        } else {
            $mesAtual = (int) date('m');
            $anoAtual = (int) date('Y');
        }

        $nomeMesAtual = $mesesNomesCompletos[$mesAtual] ?? ('Mês ' . $mesAtual);

        // Visitas pendentes — da tabela agenda
        $visitasPendentes = $agenda
            ->select('agendas.*, escolas."nome", escolas."escola_endereco"')
            ->join('escolas', 'LOWER(TRIM(escolas."nome")) = LOWER(TRIM(agendas."Nomelocal"))', 'left')
            ->where('agendas.status', 'pendente')
            ->findAll();

        $chamadosAtrasados = [];
        $totalChamadosAtrasados = 0;
        try {
            $chamadosModel = new ChamadoModel();
            $chamadosAtrasados = $chamadosModel->whereIn('status', ['Aberto', 'Em atendimento', 'Aguardando'])
                ->where('prazo <', date('Y-m-d'))->orderBy('prazo', 'ASC')->findAll(5);
            $totalChamadosAtrasados = $chamadosModel->whereIn('status', ['Aberto', 'Em atendimento', 'Aguardando'])
                ->where('prazo <', date('Y-m-d'))->countAllResults();
        } catch (\Throwable $e) {
            // A tela principal segue disponível antes da migração da nova tabela.
        }

        $totalEquipamentos = 0;
        $totalVisitas = 0;
        $totalChamados = 0;
        $totalAgendamentosGeral = 0;
        $abertos = 0;
        $resolvidos = 0;
        $naoResolvidos = 0;
        $percentResolvido = 0;
        $statusChamados = [];
        $statusChamadosGeral = [];
        $volumeMensal = ['labels' => [], 'valores' => []];
        $porTecnico = [];
        $porTecnicoMes = [];
        $porTecnicoGeral = [];
        $proximosAgendamentos = [];
        $historicoMeses = ['labels' => [], 'datasets' => [], 'tabela' => []];

        // Quem for do SETEC vê apenas o calendário e as visitas técnicas pendentes
        if (!$isSetec) {
            $equipamentosModel = new EquipamentosModel();
            $totalEquipamentos = $equipamentosModel->countAll();

            // Inclui todos os responsáveis encontrados em agendas, inclusive registros sem técnico.
            $sqlTecnicosMes = '
                SELECT COALESCE(NULLIF(TRIM("Atendidopor"), \'\'), \'Sem técnico definido\') AS tecnico,
                    COUNT(*) AS total,
                    SUM(CASE WHEN LOWER(TRIM("status")) IN (\'concluido\', \'concluído\') THEN 1 ELSE 0 END) AS concluidos
                FROM agendas
                WHERE EXTRACT(MONTH FROM "Data") = ' . (int)$mesAtual . '
                    AND EXTRACT(YEAR FROM "Data") = ' . (int)$anoAtual . '
                GROUP BY tecnico
                ORDER BY total DESC, tecnico ASC
            ';
            $porTecnico = $db->query($sqlTecnicosMes)->getResultArray();

            $porTecnicoGeral = $db->query('
                SELECT COALESCE(NULLIF(TRIM("Atendidopor"), \'\'), \'Sem técnico definido\') AS tecnico,
                    COUNT(*) AS total,
                    SUM(CASE WHEN LOWER(TRIM("status")) IN (\'concluido\', \'concluído\') THEN 1 ELSE 0 END) AS concluidos
                FROM agendas
                GROUP BY tecnico
                ORDER BY total DESC, tecnico ASC
            ')->getResultArray();

            // Para o gráfico Donut e ranking do mês, técnicos com atendimentos
            $porTecnicoMes = array_values(array_filter($porTecnico, function ($item) {
                return (int) ($item['total'] ?? 0) > 0;
            }));

            // Histórico por mês e responsável, sem corte de ano ou lista fixa de técnicos.
            $sqlHistorico = '
                SELECT 
                    COALESCE(EXTRACT(YEAR FROM a."Data"), 0) as ano,
                    COALESCE(EXTRACT(MONTH FROM a."Data"), 0) as mes,
                    COALESCE(NULLIF(TRIM(a."Atendidopor"), \'\'), \'Sem técnico definido\') as tecnico,
                    COUNT(a."AgendaId") as total
                FROM "agendas" a
                GROUP BY ano, mes, tecnico
                ORDER BY ano ASC, mes ASC, tecnico ASC
            ';
            $rowsHist = $db->query($sqlHistorico)->getResultArray();

            $rowsVolumeMensal = $db->query('
                SELECT TO_CHAR("Data", \'YYYY-MM\') AS chave, COUNT(*) AS total
                FROM agendas
                WHERE "Data" IS NOT NULL
                GROUP BY chave
                ORDER BY chave ASC
            ')->getResultArray();
            foreach ($rowsVolumeMensal as $rowVolume) {
                [$anoVolume, $mesVolume] = explode('-', $rowVolume['chave']);
                $mesVolume = (int) $mesVolume;
                $volumeMensal['labels'][] = ($mesesNomesAbrev[$mesVolume] ?? $mesVolume) . '/' . substr($anoVolume, 2);
                $volumeMensal['valores'][] = (int) $rowVolume['total'];
            }
            $registrosSemData = (int) $db->query('SELECT COUNT(*) AS total FROM agendas WHERE "Data" IS NULL')->getRow()->total;
            if ($registrosSemData > 0) {
                $volumeMensal['labels'][] = 'Sem data';
                $volumeMensal['valores'][] = $registrosSemData;
            }

            $monthsMap = [];
            $matrix = [];
            $tecnicosList = array_values(array_unique(array_column($porTecnicoGeral, 'tecnico')));
            sort($tecnicosList);

            foreach ($rowsHist as $rh) {
                $mNum = (int)$rh['mes'];
                $yNum = (int)$rh['ano'];
                $mKey = ($mNum === 0 || $yNum === 0) ? 'sem-data' : sprintf('%04d-%02d', $yNum, $mNum);
                $monthsMap[$mKey] = $mKey === 'sem-data'
                    ? 'Sem data'
                    : ($mesesNomesAbrev[$mNum] ?? $mNum) . '/' . substr((string)$yNum, 2);
                $matrix[$mKey][$rh['tecnico']] = (int)$rh['total'];
            }

            $labelsMeses = array_values($monthsMap);
            $datasetsHist = [];
            $coresTecnicos = [
                'Angelo'      => '#0284c7',
                'Laudo'       => '#10b981',
                'Luciano'     => '#f59e0b',
                'Luiz Carlos' => '#7c3aed',
                'Renan'       => '#ef4444',
                'Sergio'      => '#06b6d4',
                'Thiago'      => '#8b5cf6',
            ];

            $tabelaHistorico = [];
            foreach ($tecnicosList as $tec) {
                $dataVal = [];
                $rowTot = 0;
                foreach (array_keys($monthsMap) as $mKey) {
                    $val = $matrix[$mKey][$tec] ?? 0;
                    $dataVal[] = $val;
                    $rowTot += $val;
                }
                $datasetsHist[] = [
                    'label' => $tec,
                    'data' => $dataVal,
                    'backgroundColor' => $coresTecnicos[$tec] ?? '#94a3b8',
                ];
                $tabelaHistorico[$tec] = [
                    'valores' => $dataVal,
                    'total' => $rowTot,
                ];
            }

            $historicoMeses = [
                'labels' => $labelsMeses,
                'datasets' => $datasetsHist,
                'tabela' => $tabelaHistorico,
            ];

            // Totais por mês selecionado e visão geral de todos os registros.
            $totalChamados = $agenda
                ->where('EXTRACT(MONTH FROM "Data") =', $mesAtual)
                ->where('EXTRACT(YEAR FROM "Data") =', $anoAtual)
                ->countAllResults();
            $totalAgendamentosGeral = $agenda->countAllResults();

            // separados por status, filtrando pelo mês selecionado
            $abertos = (int) $db->query('SELECT COUNT(*) AS total FROM agendas WHERE LOWER(TRIM("status")) = \'pendente\' AND EXTRACT(MONTH FROM "Data") = ' . (int)$mesAtual . ' AND EXTRACT(YEAR FROM "Data") = ' . (int)$anoAtual)->getRow()->total;

            $resolvidos = (int) $db->query('SELECT COUNT(*) AS total FROM agendas WHERE LOWER(TRIM("status")) IN (\'concluido\', \'concluído\') AND EXTRACT(MONTH FROM "Data") = ' . (int)$mesAtual . ' AND EXTRACT(YEAR FROM "Data") = ' . (int)$anoAtual)->getRow()->total;

            $naoResolvidos = $agenda
                ->where('status', 'NA')
                ->where('EXTRACT(MONTH FROM "Data") =', $mesAtual)
                ->where('EXTRACT(YEAR FROM "Data") =', $anoAtual)
                ->countAllResults();

            $statusChamados = $agenda
                ->select('status, COUNT(*) as total')
                ->where('EXTRACT(MONTH FROM "Data") =', $mesAtual)
                ->where('EXTRACT(YEAR FROM "Data") =', $anoAtual)
                ->groupBy('status')
                ->findAll();

            $statusChamadosGeral = $db->query('
                SELECT COALESCE(NULLIF(TRIM("status"), \'\'), \'Sem status\') AS status, COUNT(*) AS total
                FROM agendas
                GROUP BY status
                ORDER BY total DESC, status ASC
            ')->getResultArray();

            // percentual resolvido
            $percentResolvido = $totalChamados > 0
                ? round(($resolvidos / $totalChamados) * 100)
                : 0;

            $totalVisitas = $agenda
                ->where('EXTRACT(MONTH FROM "Data") =', $mesAtual)
                ->where('EXTRACT(YEAR FROM "Data") =', $anoAtual)
                ->countAllResults();

            // Próximos agendamentos
            $proximosAgendamentos = $agenda
                ->where('Data >=', date('Y-m-d'))
                ->orderBy('Data', 'ASC')
                ->findAll(5);
        }

        $data = [
            'isSetec' => $isSetec,
            'usuarioSetor' => $usuarioSetor,
            'mesAtual' => $mesAtual,
            'anoAtual' => $anoAtual,
            'nomeMesAtual' => $nomeMesAtual,
            'mesNomeAtual' => $nomeMesAtual,
            'mesesDisponiveis' => $mesesDisponiveis,
            'totalEquipamentos' => $totalEquipamentos,
            'totalVisitas' => $totalVisitas,
            'totalChamados' => $totalChamados,
            'totalAgendamentosGeral' => $totalAgendamentosGeral,
            'abertos' => $abertos,
            'naoResolvidos' => $naoResolvidos,
            'percentResolvido' => $percentResolvido,
            'statusChamados' => $statusChamados,
            'statusChamadosGeral' => $statusChamadosGeral,
            'volumeMensal' => $volumeMensal,
            'visitasPendentes' => $visitasPendentes,
            'chamadosAtrasados' => $chamadosAtrasados,
            'totalChamadosAtrasados' => $totalChamadosAtrasados,
            'proximosAgendamentos' => $proximosAgendamentos,
            'porTecnico' => $porTecnico,
            'porTecnicoMes' => $porTecnicoMes,
            'porTecnicoGeral' => $porTecnicoGeral,
            'historicoMeses' => $historicoMeses,
        ];

        echo View('templates/header');
        echo View('dashboard', $data);
        echo View('templates/footer');
    }

    /**
     * Altera o status de um agendamento (visita/chamado) via AJAX.
     * Recebe: AgendaId ou VisitaId (POST), status (POST)
     */
    public function alterarStatusVisita()
    {
        $agenda = new AgendaModel();
        $idPostado = $this->request->getPost('AgendaId') ?? $this->request->getPost('VisitaId');
        $statusPostado = $this->request->getPost('status');

        if ((!is_string($idPostado) && !is_int($idPostado)) || !ctype_digit((string) $idPostado) || (int) $idPostado < 1 || !is_string($statusPostado)) {
            return $this->response->setStatusCode(422)->setJSON(['ok' => false]);
        }

        $status = mb_strtolower(trim($statusPostado), 'UTF-8');
        if (!in_array($status, ['pendente', 'concluido', 'concluida', 'concluído', 'em_atendimento', 'suspenso', 'suspensa'], true)) {
            return $this->response->setStatusCode(422)->setJSON(['ok' => false]);
        }

        $agendaId = (int) $idPostado;
        if (!$agenda->find($agendaId)) {
            return $this->response->setStatusCode(404)->setJSON(['ok' => false]);
        }
        if (!$agenda->update($agendaId, ['status' => $status])) {
            return $this->response->setStatusCode(500)->setJSON(['ok' => false]);
        }

        return $this->response->setJSON(['ok' => true]);
    }
}
