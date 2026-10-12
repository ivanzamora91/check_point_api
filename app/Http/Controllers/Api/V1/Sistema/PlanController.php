<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sistema\SolicitudPlan;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Catálogo de planes. No se eliminan: se desactivan para que no se asignen en nuevas suscripciones.
 */
class PlanController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return PlanResource::collection(Plan::orderByDesc('activo')->orderBy('nombre')->get());
    }

    public function store(SolicitudPlan $request): PlanResource
    {
        return PlanResource::make(Plan::create($request->validated()));
    }

    public function update(SolicitudPlan $request, Plan $plan): PlanResource
    {
        $plan->update($request->validated());

        return PlanResource::make($plan);
    }
}
