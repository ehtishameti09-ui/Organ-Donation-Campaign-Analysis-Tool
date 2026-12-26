<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Undoes dataset:import. Deletes exactly the accounts the import created
 * (dataset_records.action = created) and anything that was later made from
 * them: matches, offers, organs, bookings, notifications, logs. People who were
 * only linked (already in the system before the import) are kept untouched.
 *
 * Someone outside the dataset who picked a dataset hospital keeps their
 * account; only that hospital reference is cleared.
 */
class RemoveDataset extends Command
{
    protected $signature = 'dataset:remove
        {--dataset=odcat_dataset : Which import to remove}
        {--force : Do not ask for confirmation}';

    protected $description = 'Remove everything dataset:import created, and nothing else';

    public function handle(): int
    {
        $dataset = $this->option('dataset');
        $created = DB::table('dataset_records')->where('dataset', $dataset)->where('action', 'created');
        $hospitals = (clone $created)->where('record_type', 'hospital')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $all = (clone $created)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $linked = DB::table('dataset_records')->where('dataset', $dataset)->where('action', 'linked')->count();

        if (!$all && !$linked) {
            $this->info("Nothing from \"{$dataset}\" is in the system.");
            return self::SUCCESS;
        }

        $H = $hospitals ?: [0];
        $A = $all ?: [0];
        $outsiders = fn () => DB::table('users')->whereNotIn('id', $A);

        $plan = [
            'Accounts the import created'              => DB::table('users')->whereIn('id', $A)->count(),
            '  of which hospitals'                     => count($hospitals),
            'Organs from or to them'                   => $this->organs($A, $H)->count(),
            'Match offers involving them'              => $this->offers($A, $H)->count(),
            'Surgery bookings'                         => $this->bookings($A, $H)->count(),
            'Activity and audit log entries'           => $this->activities($A, $H)->count() + DB::table('action_logs')->whereIn('user_id', $A)->count(),
            'Other accounts that chose a dataset hospital (kept; hospital cleared)' =>
                $outsiders()->where(fn ($q) => $q->whereIn('preferred_hospital_id', $H)->orWhereIn('linked_hospital_id', $H))->count(),
            'People who were already in the system (kept as they are)' => $linked,
        ];
        $this->table(['What', 'Rows'], collect($plan)->map(fn ($n, $k) => [$k, $n])->values()->all());

        if (!$this->option('force') && !$this->confirm("Remove the \"{$dataset}\" import as listed above?", false)) {
            $this->comment('Nothing was removed.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($A, $H, $dataset, $outsiders) {
            // Things made from dataset people or at dataset hospitals.
            $organIds = $this->organs($A, $H)->pluck('id')->all() ?: [0];
            DB::table('surgery_bookings')->where(fn ($q) => $q->whereIn('organ_id', $organIds))->orWhereIn('id', $this->bookings($A, $H)->pluck('id'))->delete();
            DB::table('organs')->whereIn('id', $organIds)->delete(); // events, follow-ups, appointments cascade
            DB::table('transplant_follow_ups')->whereIn('recipient_user_id', $A)->orWhereIn('hospital_id', $H)->delete();
            DB::table('transplant_follow_up_appointments')->whereIn('hospital_id', $H)->delete();
            DB::table('case_approvals')->whereIn('id', $this->offers($A, $H)->pluck('id'))->delete();
            DB::table('allocation_decisions')->whereIn('hospital_id', $H)->orWhereIn('decided_by', $A)->delete();
            DB::table('surgical_resources')->whereIn('hospital_id', $H)->orWhereIn('user_id', $H)->delete();
            DB::table('case_appeals')->whereIn('hospital_id', $H)->delete();
            DB::table('governance_alerts')->whereIn('hospital_id', $H)->delete();
            $this->activities($A, $H)->delete();
            DB::table('action_logs')->whereIn('user_id', $A)->delete();

            // Logins and roles have no foreign key to users.
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $A)->delete();
            DB::table('sessions')->whereIn('user_id', $A)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $A)->delete();
            DB::table('model_has_permissions')->where('model_type', User::class)->whereIn('model_id', $A)->delete();

            // Keep outside accounts; just drop their link to a hospital that is going.
            $outsiders()->whereIn('preferred_hospital_id', $H)->update(['preferred_hospital_id' => null]);
            $outsiders()->whereIn('linked_hospital_id', $H)->update(['linked_hospital_id' => null]);

            // The accounts themselves; profiles, documents, notifications,
            // allocation runs and admin requests cascade.
            foreach (array_chunk($A, 500) as $chunk) {
                DB::table('users')->whereIn('id', $chunk)->delete();
            }
            DB::table('dataset_records')->where('dataset', $dataset)->delete();
        });

        foreach (['hospitals:overview:v1', 'allocation:hospital-distances', 'governance:snapshot',
                  'public:overview:v1', 'public:login:v1'] as $key) {
            Cache::forget($key);
        }
        \App\Support\DataCache::bump();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info("Removed the \"{$dataset}\" import.");
        return self::SUCCESS;
    }

    private function organs(array $A, array $H)
    {
        return DB::table('organs')->where(fn ($q) => $q->whereIn('donor_user_id', $A)->orWhereIn('recipient_user_id', $A)->orWhereIn('hospital_id', $H));
    }

    private function offers(array $A, array $H)
    {
        return DB::table('case_approvals')->where(fn ($q) => $q->whereIn('donor_user_id', $A)->orWhereIn('recipient_user_id', $A)
            ->orWhereIn('hospital_id', $H)->orWhereIn('recipient_hospital_id', $H));
    }

    private function bookings(array $A, array $H)
    {
        return DB::table('surgery_bookings')->where(fn ($q) => $q->whereIn('recipient_user_id', $A)->orWhereIn('hospital_id', $H));
    }

    private function activities(array $A, array $H)
    {
        return DB::table('activities')->where(fn ($q) => $q->whereIn('user_id', $A)->orWhereIn('actor_id', $A)->orWhereIn('scope_hospital_id', $H));
    }
}
