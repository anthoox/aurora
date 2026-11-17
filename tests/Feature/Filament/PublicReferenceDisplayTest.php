<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\BookingHistoryRelationManager;
use App\Filament\Resources\Customers\RelationManagers\BookingsRelationManager;
use App\Filament\Resources\Interactions\Pages\ListInteractions;
use App\Filament\Resources\Interactions\Pages\ViewInteraction;
use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class PublicReferenceDisplayTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private array $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->createCrmUser('operator'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'ana@example.test']);
        $source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'test', 'is_active' => true]);
        $service = Service::create(['name' => 'Consulta']);
        $this->context = ['customer_id' => $customer->id, 'source_id' => $source->id, 'service_id' => $service->id];
    }

    public static function resources(): iterable
    {
        yield 'contacts' => [ContactMessage::class, ListContactMessages::class, ViewContactMessage::class, 'interactions.view'];
        yield 'requests' => [Interaction::class, ListInteractions::class, ViewInteraction::class, 'interactions.view'];
        yield 'bookings' => [Booking::class, ListBookings::class, ViewBooking::class, 'bookings.view'];
    }

    private function record(string $model, bool $historical = false, array $extra = []): Model
    {
        $attributes = match ($model) {
            ContactMessage::class => [
                'customer_id' => $this->context['customer_id'], 'source_id' => $this->context['source_id'],
                'first_name' => 'Ana', 'email' => 'ana@example.test', 'message' => 'Hola', 'status' => 'nuevo',
            ],
            Interaction::class => [...$this->context, 'origin_type' => 'booking', 'status' => 'nuevo', 'booking_mode' => 'request_only'],
            Booking::class => [...$this->context, 'booking_mode' => 'request_only', 'status' => 'pendiente'],
        };
        $attributes = array_replace($attributes, $extra);
        if ($historical) {
            // Historical SQL fixtures deliberately bypass issuance; reads must never backfill them.
            $id = DB::table((new $model)->getTable())->insertGetId($attributes);

            return $model::findOrFail($id);
        }

        return $model::create($attributes);
    }

    #[DataProvider('resources')]
    public function test_lists_and_details_show_searchable_copyable_references_without_backfill(
        string $model, string $list, string $view, string $permission,
    ): void {
        $record = $this->record($model);
        $other = $this->record($model);
        $historical = $this->record($model, historical: true);
        $reference = $record->public_reference;
        $before = DB::table('public_references')->orderBy('id')->get()->toJson();

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            // Measure one render only: Filament's table assertions may reload records.
            $page = Livewire::test($list);
            $referenceQueries = array_filter(DB::getQueryLog(), fn (array $query): bool =>
                str_contains($query['query'], 'from `public_references`'));
            $this->assertCount(1, $referenceQueries, 'References must load in one query for the entire list.');
        } finally {
            DB::disableQueryLog();
        }
        $page->assertCanSeeTableRecords([$record, $other, $historical])
            ->assertSee($reference)->assertSee('Sin referencia')
            ->assertTableColumnStateSet('publicReferenceRecord.public_reference', $reference, $record);
        $column = $page->instance()->getTable()->getColumn('publicReferenceRecord.public_reference');
        $this->assertSame('Referencia', $column->getLabel());
        $this->assertTrue($column->isCopyable($reference));
        foreach ($page->instance()->getTableRecords() as $row) {
            $this->assertTrue($row->relationLoaded('publicReferenceRecord'));
        }
        $page->searchTable($reference)
            ->assertCanSeeTableRecords([$record])
            ->assertCanNotSeeTableRecords([$other, $historical]);
        $page->searchTable(substr($reference, 4))->assertCanSeeTableRecords([$record]);

        $detail = Livewire::test($view, ['record' => $record->id])->assertSee($reference);
        $this->assertTrue($detail->instance()->getRecord()->relationLoaded('publicReferenceRecord'));
        Livewire::test($view, ['record' => $historical->id])->assertSee('Sin referencia');
        if ($model === Booking::class) {
            $page->searchTable('')->assertSee('ID interno')->assertSee('RES-'.$record->id);
            $detail->assertSee('ID interno')->assertSee('RES-'.$record->id);
        }
        $this->assertSame($before, DB::table('public_references')->orderBy('id')->get()->toJson());
        $this->assertNull($historical->fresh()->public_reference);

        // A reference does not grant access without the resource's existing permission.
        $user = $this->createCrmUser('operator');
        $user->roles->first()->revokePermissionTo($permission);
        $this->actingAs($user);
        Livewire::test($list)->assertForbidden();
        Livewire::test($view, ['record' => $record->id])->assertForbidden();
    }

    public function test_non_booking_interactions_show_not_applicable_without_issuing_a_reference(): void
    {
        $record = $this->record(Interaction::class, extra: ['origin_type' => 'contact']);
        Livewire::test(ListInteractions::class)->assertSee('No aplica')->assertDontSee('Sin referencia');
        Livewire::test(ViewInteraction::class, ['record' => $record->id])->assertSee('No aplica');
        $this->assertDatabaseCount('public_references', 0);
    }

    public static function bookingManagers(): iterable
    {
        yield 'upcoming' => [BookingsRelationManager::class, 'pendiente'];
        yield 'history' => [BookingHistoryRelationManager::class, 'cancelada'];
    }

    #[DataProvider('bookingManagers')]
    public function test_customer_booking_tables_distinguish_public_reference_and_internal_id(string $manager, string $status): void
    {
        $record = $this->record(Booking::class, extra: ['status' => $status]);
        $historical = $this->record(Booking::class, historical: true, extra: ['status' => $status]);
        $page = Livewire::test($manager, ['ownerRecord' => $record->customer, 'pageClass' => ViewCustomer::class])
            ->assertCanSeeTableRecords([$record, $historical])
            ->assertSee($record->public_reference)->assertSee('Sin referencia')
            ->assertSee('ID interno')->assertSee('RES-'.$record->id);
        foreach ($page->instance()->getTableRecords() as $row) {
            $this->assertTrue($row->relationLoaded('publicReferenceRecord'));
        }
        $page->searchTable($record->public_reference)
            ->assertCanSeeTableRecords([$record])->assertCanNotSeeTableRecords([$historical]);
    }
}
