<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\{
    Vehicle,
    Document,
    PlantVehicle,
    PlantVehicleDeleted,
    PlantVehicleAdded
};
use App\Rules\{
    ValidityRule,
    PlantCheckingRule
};
use Carbon\Carbon;
use Auth;
use DB;
use Storage;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;

class VehicleController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {   
        $sales = Auth::user()->roles->first()->id == '10'; //check role if sales
        $it = Auth::user()->roles->first()->id == '1';
        $user_plants = [];
        $user_indicator_id = Auth::user()->indicator_id ?? null;
        if($sales){
            if($user_indicator_id == 1){
                $user_plants = Auth::user()->plants->pluck('id')->toArray();
            }
        }
        $vehicles = Vehicle::with('category','capacity', 'indicator', 'good', 'basedTruck', 'contract', 'documents', 'user','vendor', 'subconVendor','gpsdevice','gpsdeviceattachments')
            ->when($sales, function ($query) use ($user_plants, $user_indicator_id){
                $query
                // ->whereHas('vendor', function ($vendorQuery) {
                //     $vendorQuery->whereNotNull('vendor_code_bu_managed');
                // })
                ->with('plants')
                ->where('is_bu_managed',1)
                ->whereHas('plants', function ($plantQuery) use ($user_plants, $user_indicator_id) {
                    // filter for specific plants users assigned
                    if($user_indicator_id == 1){
                        $plantQuery->whereIn('plants.id', $user_plants);
                        // $plantQuery->where('indicator_id', $user_indicator_id);
                    }
                });
            })
            // , function ($query) use ($it){
            //     if(!$it){
            //         $query->whereHas('vendor', function ($vendorQuery) {
            //             $vendorQuery->whereNull('vendor_code_bu_managed');
            //         });
            //     }
            // })
            // ->when((!$sales && !$it), function($query){
            //     $query->where('is_bu_managed',0);
            // })
            ->when(Auth::user()->level() < 4, function ($query){
                $query->whereIn('based_truck_id', Auth::user()->basedTrucks->pluck('id'));
            })->orderBy('id', 'desc')->get();
        return $vehicles;
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $request->validate([
            'plate_number' => ['required', ($request->category_id == 2) ? 'max:20' : 'max:8','regex:/^[\s0-9A-Za-z]+$/', new ValidityRule($request->validity_start_date,'Add',null,$request->validity_end_date)],
            'category_id' => 'required',
            'capacity_id' => 'required',
            'vendor_id' => ['required', new PlantCheckingRule($request->plants)],
            'allowed_total_weight' => 'integer',
            'subcon_vendor_id' => $request->vendor_id == '26' || $request->subcon_vendor_id ? ['required', new PlantCheckingRule($request->plants)] : '',
            'contract_id' => 'required_if:vendor_id,==,26',
            'indicator_id' => 'required',
            'remarks' => 'max:40',
            'based_truck_id' => 'required',
            'validity_start_date' => 'required',
            'validity_end_date' => 'required|after_or_equal:validity_start_date',
            'attachments' => 'required',
            'plants' => 'required',
        ]);
        

        DB::beginTransaction();
        try {
            if($vehicle = Vehicle::create([
                'user_id' => Auth::user()->id, 
                'is_bu_managed' => (Auth::user()->roles->first()->id == '10') ? 1 : 0 //check role if sales
                ] + $request->all())){
                    
                $attachments = $request->file('attachments');
                if(!empty($attachments)){   
                    foreach($attachments as $attachment){
                        $filename = $attachment->getClientOriginalName();
                        $path = Storage::disk('public')->put('document', $attachment);
                        $uploadedFile = $this->uploadFiles($vehicle->id, $path, $filename);
                    }
                }
                 
                $vehicle->plants()->sync(explode(",",$request->plants));
    
                foreach(explode(",",$request->plants) as $newPlant){                             
                    $plantVehicle = PlantVehicle::where('vehicle_id', $vehicle->id)->where('plant_id', $newPlant)->first();
                    PlantVehicleAdded::create(['plant_vehicle_id' => $plantVehicle->id, 
                        'plant_id' => $newPlant, 
                        'vehicle_id'=> $vehicle->id,
                        'user_id' => Auth::user()->id
                    ]);
                }

                DB::commit();
                return Vehicle::with('category','capacity', 'indicator', 'good', 'basedTruck', 'contract', 'documents', 'user', 'vendor', 'subconVendor', 'plants','gpsdevice','gpsdeviceattachments')->where('id', $vehicle->id)->first();
            }

        } catch (Exception $e) {
            DB::rollBack();
        }
    }

    /**
     * Uploading files for ccir
     *
     * @return \Illuminate\Http\Response
     */
    public function uploadFiles($vehicleId,$path, $filename)
    {
        $document = new Document;
        $document->vehicle_id = $vehicleId;
        $document->path = $path;
        $document->file_name = $filename;
        $document->save();
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        return Vehicle::with('category','capacity', 'indicator', 'good', 'basedTruck', 'contract', 'documents', 'user','vendor', 'subconVendor','gpsdevice','gpsdeviceattachments','plants')
            ->where('id',$id)
            ->first();
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Vehicle $vehicle)
    {
        $request->validate([
            'plate_number' => ['required', ($request->category_id == 2) ? 'max:20' : 'max:8','regex:/^[\s0-9A-Za-z]+$/', new ValidityRule($request->validity_start_date,'Edit',$vehicle->id,$request->validity_end_date)],
            'category_id' => 'required',
            'capacity_id' => 'required',
            'vendor_id' => ['required', new PlantCheckingRule($request->plants)],
            'allowed_total_weight' => 'integer',
            'subcon_vendor_id' => $request->vendor_id == '26' || $request->subcon_vendor_id ? ['required', new PlantCheckingRule($request->plants)] : '',
            'contract_id' => 'required_if:vendor_id,==,26',
            'indicator_id' => 'required',
            'remarks' => 'max:40',
            'based_truck_id' => 'required',
            'validity_start_date' => 'required',
            'validity_end_date' => 'required|after_or_equal:validity_start_date',
            'plants' => 'required',
            'old_plants' => 'required'
        ]);
        
        DB::beginTransaction();
        try {

            if($vehicle->update(['user_id' => Auth::user()->id] + $request->all())){

                    $attachments = $request->file('attachments');
                    // return $attachments;
                    if(!empty($attachments)){
                        foreach($attachments as $attachment){
                            $filename = $attachment->getClientOriginalName();
                            $path = Storage::disk('public')->put('document', $attachment);
                            $uploadedFile = $this->uploadFiles($vehicle->id, $path, $filename);
                        }
                    }
                

                $plantVehicles = PlantVehicle::where('vehicle_id', $vehicle->id)->whereNotIn('plant_id', explode(",",$request->plants))->get();
                
                foreach($plantVehicles as $plantVehicle){                             
    
                    PlantVehicleDeleted::create(['plant_vehicle_id' => $plantVehicle['id'], 
                        'plant_id' => $plantVehicle['plant_id'], 
                        'vehicle_id'=> $plantVehicle['vehicle_id'],
                        'user_id' => Auth::user()->id
                    ]);
                }
    
                $vehicle->plants()->sync(explode(",",$request->plants));
    
                $newPlants =  array_diff(explode(",",$request->plants), explode(",",$request->old_plants));
    
                foreach($newPlants as $newPlant){                             
                    $plantVehicle = PlantVehicle::where('vehicle_id', $vehicle->id)->where('plant_id', $newPlant)->first();
                    PlantVehicleAdded::create(['plant_vehicle_id' => $plantVehicle->id, 
                        'plant_id' => $newPlant, 
                        'vehicle_id'=> $vehicle->id,
                        'user_id' => Auth::user()->id
                    ]);
                }
                
                DB::commit();

                return Vehicle::with('category','capacity', 'indicator', 'good', 'basedTruck', 'contract', 'documents', 'user', 'vendor', 'subconVendor', 'plants','gpsdevice','gpsdeviceattachments')->where('id', $vehicle->id)->first();
            }

        } catch (Exception $e) {
            DB::rollBack();
        }
    }

    public function filterVehicle(Request $request){
       
        $date_today = Carbon::now()->format('Y-m-d');
        $operator = $request->operator;
        $gps = $request->filter_gps;
        $base_truck_ids = $request->filter_based_trucks;
        $sales = Auth::user()->roles->first()->id == '10'; //check role if sales

        return Vehicle::with('category','capacity', 'indicator', 'good', 'basedTruck', 'contract', 'documents', 'user','vendor', 'subconVendor','gpsdevice','gpsdeviceattachments')
                            ->when($sales, function ($query){
                                $query->whereHas('vendor', function ($vendorQuery) {
                                    $vendorQuery->whereNotNull('vendor_code_bu_managed');
                                });
                            }, function ($query) {
                                $query->whereHas('vendor', function ($vendorQuery) {
                                    $vendorQuery->whereNull('vendor_code_bu_managed');
                                });
                            })
                            ->when(!empty($operator), function ($query) use($operator,$date_today) {
                                $query->where('validity_end_date',$operator,$date_today);
                            })
                            ->when(!empty($gps),function ($query) use ($gps){
                                if($gps == 'Yes'){
                                    $query->whereHas('gpsdevice');
                                    // $query->whereNotNull('gps_device_id');
                                    // $query->where('gps_device_id' , '!=' , '0');
                                }elseif($gps == 'No'){
                                    $query->doesntHave('gpsdevice');
                                    // $query->whereNull('gps_device_id');
                                    // $query->where('gps_device_id' , '==' , '0');
                                }
                            })
                            ->when(isset($base_truck_ids), function ($query) use($base_truck_ids){
                                $base_truck_ids_arr = explode(',',$base_truck_ids);
                                $query->whereIn('based_truck_id',$base_truck_ids_arr);  
                            }) 
                            ->orderBy('id', 'desc')->get();
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */



    public function destroy(Vehicle $vehicle)
    {
        if($vehicle->delete()){
            return $vehicle;
        }
    }

    public function getVehicleGps(Request $request){
        $this->validate($request,[
            'plate_number' => 'required'
        ]);

        $vehicle = Vehicle::whereHas('gpsdevice')->where('plate_number', $request->input('plate_number'))->get();
        $vehicle_data = [];
        $vehicle_data['plate_number'] = $request->input('plate_number');
        if(count($vehicle)){
            $vehicle_data['with_gps'] = "Yes";
        }
        else{
            $vehicle_data['with_gps'] = "No";
        }

        return $vehicle_data;

    }


    public function vehicleGPS(Request $request){
        $plate_number = $request->plate_number;

        $client = new Client();
        $user_api_hash = '$2y$10$uk.Vyi6TLWYEDqkQUdQAcuWWvCC1.DQShR36GmUZeOuir602xiVq2';

        $default_headers = [
            'cache-control' => 'no-cache',
            'Connection' => 'keep-alive',
            'Content-Length' => '961',
            'Accept-Encoding' => 'gzip, deflate',
            'Host' => 'gpstracker.lafilgroup.com',
            'Cache-Control' => 'no-cache',
            'Accept' => '*/*',
            'content-type' => 'application/x-www-form-urlencoded',
        ];

        try {

            $response = $client->get('https://gpstracker.lafilgroup.com/api/get_devices?user_api_hash='.$user_api_hash); 

            $device_data = $response->getBody();
            $device_data = json_decode($device_data, true);
            
            $gps_details_arr = [];
            foreach($device_data as $gps_detail){

                foreach($gps_detail['items'] as $item){
                    if($item['name'] == $plate_number){
                        $gps_details_arr = $item;
                    }
                }
            }

            return $gps_details_arr;

        }catch (BadResponseException $ex) {
            $response = $ex->getResponse()->getBody();
            return json_decode($response, true);
        }
    }
}
