<?php

namespace App\Controllers;

use App\Models\EscolasModel;
use App\Controllers\BaseController;
use App\Models\AgendaModel;
use App\Models\FieldsModel;

class Agenda extends BaseController
{
    public function agenda()
    {
        $agendas_model = new AgendaModel();
        $fields = new FieldsModel();
        $nomeFields = $fields->findAll();
        $status  = $this->request->getGet('status');
        $periodo = $this->request->getGet('periodo') ?? 'mes';
        $mes     = $this->request->getGet('mes') ?? date('m');
        $ano     = $this->request->getGet('ano') ?? date('Y');

        $query = $agendas_model;

        if ($periodo !== 'todos') {
        $query = $query
            ->where('EXTRACT(MONTH FROM "Data") =', $mes)
            ->where('EXTRACT(YEAR FROM "Data") =', $ano);
        }

    $agendas = $query->orderBy('Data', 'DESC')->findAll();

    // Dados antigos podem ter sido gravados com espaço, underscore ou caixa diferente.
    $normalizarStatus = static function ($valor): string {
        $valor = mb_strtolower(trim((string) $valor), 'UTF-8');
        $valor = str_replace(' ', '_', $valor);
        if ($valor === 'concluído' || $valor === 'concluída') {
            return 'concluido';
        }
        return $valor;
    };

    if ($status !== null && $status !== '') {
        $statusNormalizado = $normalizarStatus($status);
        $agendas = array_values(array_filter($agendas, static function ($agenda) use ($normalizarStatus, $statusNormalizado): bool {
            return $normalizarStatus($agenda['status'] ?? '') === $statusNormalizado;
        }));
    }

    $escola_model = new EscolasModel();
    $escolas = $escola_model->findAll();

    $totalGeral = count($agendas);
    $totalConcluido = 0;
    $totalPendente = 0;
    $totalEmAtendimento = 0;

    foreach ($agendas as $itemAg) {
        $stAg = $normalizarStatus($itemAg['status'] ?? '');
        if ($stAg === 'concluido') {
            $totalConcluido++;
        } elseif ($stAg === 'pendente') {
            $totalPendente++;
        } elseif ($stAg === 'em_atendimento') {
            $totalEmAtendimento++;
        }
    }

    $data = [
        'agendas'     => $agendas,
        'escolas'     => $escolas,
        'tecnicos'    => $nomeFields,
        'mesAtual'    => $mes,
        'anoAtual'    => $ano,
        'statusAtual' => $status,
        'periodoAtual'=> $periodo,
        'statsAgenda' => [
            'total'         => $totalGeral,
            'concluido'     => $totalConcluido,
            'pendente'      => $totalPendente,
            'emAtendimento' => $totalEmAtendimento,
        ]
    ];

    echo View('templates/header');
    echo View('agendas', $data);
    echo View('templates/footer');

    }

    public function cadastrar()
    {
        $dados = $this->request
                        ->getVar();

        $agendas_model = new AgendaModel();

        $agendas_model->insert($dados);

       return redirect()->to('/agenda/agenda?alert=successCreate');
    }

    public function excluir($AgendaId)
    {
        $agenda_model = new AgendaModel();

        $agenda_model
                ->where('AgendaId', $AgendaId)
                ->delete();

        return redirect()->to('/agenda/agenda?alert=successDelete');
    }

    public function editar()
    {
        $dados = $this->request
                        ->getVar();

        $agenda_model = new AgendaModel();

        $agenda_model
                ->where('AgendaId', $dados['AgendaId'])
                ->set($dados)
                ->update();
         return redirect()->to('/agenda/agenda?alert=successEdit');
    }

    public function alterarStatus(){
        $idPostado = $this->request->getPost('AgendaId');
        $statusPostado = $this->request->getPost('status');
        if ((!is_string($idPostado) && !is_int($idPostado)) || !ctype_digit((string) $idPostado) || (int) $idPostado < 1 || !is_string($statusPostado)) {
            return $this->response->setStatusCode(422)->setBody('invalid');
        }

        $status = mb_strtolower(trim($statusPostado), 'UTF-8');
        if (!in_array($status, ['pendente', 'concluido', 'concluído', 'em_atendimento', 'suspenso'], true)) {
            return $this->response->setStatusCode(422)->setBody('invalid');
        }

        $agendaModel = new AgendaModel();
        $id = (int) $idPostado;
        if (!$agendaModel->find($id)) {
            return $this->response->setStatusCode(404)->setBody('not_found');
        }
        if (!$agendaModel->update($id, ['status' => $status])) {
            return $this->response->setStatusCode(500)->setBody('error');
        }

        return $this->response->setBody('ok');
    }

    public function alterarAtendidoPor(){
    $agenda_model = new AgendaModel();

    $agenda_model->update( $this->request->getPost('AgendaId'),

    ['Atendidopor' => $this->request->getPost('atendidopor')] );

    return "ok";
    }

    public function json()
{
    $agenda_model = new AgendaModel();
    $agendas = $agenda_model->findAll();

    $eventos = [];

    foreach ($agendas as $a) {

    switch ($a['status']) {
            case 'concluido':
                $cor = '#28a745'; // verde
                break;

            case 'pendente':
                $cor = '#ffc107'; // amarelo
                break;

            case 'Em atendimento':
                $cor = '#dc3545'; // vermelho
                break;

            default:
                $cor = '#007bff'; // azul padrão
        }
        $eventos[] = [
    'id'    => $a['AgendaId'],
    'title' => $a['Nomelocal'],
    'start' => $a['Data'],
    'color' => $a['status']
];
    }

    return $this->response->setJSON($eventos);
}
}

