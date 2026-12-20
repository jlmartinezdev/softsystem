<?php

namespace App\Exports;

use App\Articulo;
use DB;
use Maatwebsite\Excel\Concerns\FromQuery;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use Maatwebsite\Excel\Concerns\WithProperties;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\Exportable;

class ArticulosExport implements FromQuery,WithColumnFormatting, WithHeadings, WithStyles,WithProperties,WithColumnWidths
{
    use Exportable;

    public function filtro($request)
    {
        $this->request = $request;
        
        return $this;
    }
    
    public function query()
    {
        $criterios = ["producto_nombre","producto_c_barra"];
        $columnas= ["articulos.producto_nombre","articulos.articulos_cod", "articulos.pre_venta1"];
        $columna = isset($columnas[$this->request->col]) ? $columnas[$this->request->col] : "articulos.producto_nombre";
        $criterio = isset($criterios[$this->request->criterio]) ? $criterios[$this->request->criterio] : "producto_nombre";
        $ord = in_array(strtoupper((string) $this->request->ord), ['ASC', 'DESC']) ? strtoupper((string) $this->request->ord) : 'ASC';
        $seccion= $this->request->seccion;
        $buscar = $this->request->buscar;
        $idsucursal= isset($this->request->suc) ? $this->request->suc : null;
        
            $articulos = Articulo::query()->join('stock', 'articulos.articulos_cod', '=', 'stock.articulos_cod')
            ->join('presentacion','articulos.present_cod','=','presentacion.present_cod')
            ->select( 'articulos.producto_c_barra',DB::raw('TRIM(articulos.producto_nombre)'),DB::raw('TRIM(presentacion.present_descripcion)'),'articulos.pre_venta1',DB::raw('SUM(stock.cantidad) AS cantidad'))
            ->where('articulos.producto_c_barra', '!=', \App\Support\ArticuloLibre::CODIGO_BARRA)
            ->descripcion($buscar)
            ->seccion($seccion)
            ->bysucursal($idsucursal)
            ->having('cantidad','>',0)
            ->groupBy('articulos.articulos_cod')
            ->orderBy($columna, $ord); 
                
        return $articulos;
    }
    public function headings(): array
    {
        return [
            'Cod. Barra',
            'Articulo',
            'Seccion',
            'Precio Venta',
            'Stock'
        ];
    }
    public function columnWidths(): array
    {
        return [
            'A' => 18,
            'B' => 55, 
            'C' => 30,
            'D' => 14,
            'E' => 6           
        ];
    }
    public function columnFormats(): array
    {
        return [
            'D' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }
    public function styles(Worksheet $sheet)
    {
        return [
            // Style the first row as bold text.
            1    => ['font' => ['bold' => true],'borders'=>['allBorders'=>['borderStyle'=>true]]],

        ];
    }
    public function properties(): array
    {
        return [
            'creator'        => 'Softsystem v2.0',
            'lastModifiedBy' => 'By @jlmartinezpy',
            'title'          => 'Articulos',
            'description'    => 'Lista de articulos con stcok',
            'subject'        => 'Articulos',
            'keywords'       => 'articulos,export,spreadsheet',
            'category'       => 'Sistema Informatico',
            'manager'        => 'JL Martinez',
            'company'        => 'controlhig.com',
        ];
    }
}
